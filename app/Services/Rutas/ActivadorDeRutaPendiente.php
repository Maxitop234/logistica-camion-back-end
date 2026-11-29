<?php

namespace App\Services\Rutas;

use App\Models\AuditLog;
use App\Models\Chofer;
use App\Models\NotificacionChofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use App\Services\GpsTelemetryService;
use App\Services\OsmRouteOptimizerService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Calcula una ruta `pendiente_ubicacion` cuando se conoce su origen y la deja
 * `planificada`. Si la ruta se creó sin puntos, primero los elige con su
 * criterio. Se aplica una sola vez aunque lleguen varias posiciones a la vez.
 */
class ActivadorDeRutaPendiente
{
    public function __construct(private readonly OsmRouteOptimizerService $optimizador) {}

    /**
     * Usa la primera posición válida del lote para calcular la ruta pendiente
     * del chofer. La posición no se guarda como telemetría (no hay jornada en
     * curso): solo queda como origen de la ruta.
     *
     * @param  list<array<string, mixed>>  $pings
     * @return int|null Id de la ruta calculada.
     */
    public function conPings(Chofer $chofer, array $pings): ?int
    {
        $ruta = Ruta::where('chofer_id', $chofer->id)
            ->where('estado', Ruta::ESTADO_PENDIENTE_UBICACION)
            ->latest('id')
            ->first();
        if (! $ruta instanceof Ruta) {
            return null;
        }

        // Sirven las posiciones tomadas desde que existe la ruta, aunque lleguen tarde (cola sin señal).
        $desde = $ruta->created_at?->copy()->subMinutes(GpsTelemetryService::VIGENCIA_ORIGEN_MINUTOS);

        $valido = collect($pings)
            ->filter(function (array $ping) use ($ruta, $desde): bool {
                $capturado = Carbon::parse((string) $ping['capturado_en']);

                return (! isset($ping['ruta_id']) || (int) $ping['ruta_id'] === $ruta->id)
                    && (config('app.demo_mode') || ! ($ping['simulado'] ?? false))
                    && (($ping['precision_m'] ?? null) === null || (float) $ping['precision_m'] <= GpsTelemetryService::MAX_PRECISION_M)
                    && ($desde === null || $capturado->greaterThanOrEqualTo($desde))
                    && $capturado->lessThanOrEqualTo(now()->addMinutes(2));
            })
            ->sortBy(fn (array $ping): int => (int) Carbon::parse((string) $ping['capturado_en'])->getTimestampMs())
            ->first();

        if ($valido === null) {
            return null;
        }

        $origen = Extremo::gps((float) $valido['latitud'], (float) $valido['longitud']);

        return $this->activar($ruta, $origen, $chofer->user) ? $ruta->id : null;
    }

    /**
     * @return bool `false` si la ruta ya no estaba pendiente o no había puntos
     *              que asignarle (queda pendiente con un aviso).
     */
    public function activar(Ruta $ruta, Extremo $origen, ?User $actor): bool
    {
        $destino = $ruta->destino();
        if ($ruta->seleccion_criterio !== null && ! $this->reservarPuntos($ruta, $origen, $actor)) {
            return false;
        }
        $paradas = $ruta->paradas()->with('punto')->get();

        // OSRM se consulta fuera de la transacción: no debe retener bloqueos.
        $calculo = $this->optimizador->optimizar(
            $paradas->map(fn (RutaPunto $p): Punto => $p->punto)->values(),
            $origen->latitud,
            $origen->longitud,
            now(),
            $destino->latitud,
            $destino->longitud,
        );

        return DB::transaction(function () use ($ruta, $origen, $destino, $actor, $calculo): bool {
            $bloqueada = Ruta::whereKey($ruta->id)->lockForUpdate()->first();
            if (! $bloqueada instanceof Ruta || $bloqueada->estado !== Ruta::ESTADO_PENDIENTE_UBICACION) {
                return false;
            }

            AplicadorDeOrden::aplicar($bloqueada, $calculo['paradas']);

            $bloqueada->update([
                'estado' => Ruta::ESTADO_PLANIFICADA,
                'distancia_estimada_km' => $calculo['distancia_km'],
                'duracion_estimada_min' => $calculo['duracion_min'],
                'encoded_polyline' => $calculo['encoded_polyline'],
                'activada_en' => $origen->tipo === Extremo::GPS ? now() : null,
                ...$origen->columnas('origen'),
                ...$destino->columnas('destino'),
            ]);

            NotificacionChofer::crear(
                $bloqueada->chofer_id,
                NotificacionChofer::TIPO_RUTA_GENERADA,
                'Tu ruta está lista',
                "La ruta #{$bloqueada->id} ya tiene su recorrido. Revísala en «Mi ruta».",
            );

            AuditLog::registrar('ruta_calculada', $actor, request(), [
                'ruta_id' => $bloqueada->id,
                'chofer_id' => $bloqueada->chofer_id,
                'origen' => $origen->tipo,
                'fuente_ruteo' => $calculo['fuente'],
            ]);

            return true;
        });
    }

    /**
     * Elige y reserva los puntos de una ruta creada sin ellos, entre los que
     * estén libres en su fecha. Desde el GPS se intenta una sola vez; el
     * administrador puede volver a intentarlo eligiendo el origen.
     *
     * @return bool Si la ruta quedó con paradas para ordenar.
     */
    private function reservarPuntos(Ruta $ruta, Extremo $origen, ?User $actor): bool
    {
        return DB::transaction(function () use ($ruta, $origen, $actor): bool {
            $bloqueada = Ruta::whereKey($ruta->id)->lockForUpdate()->first();
            if (! $bloqueada instanceof Ruta || $bloqueada->estado !== Ruta::ESTADO_PENDIENTE_UBICACION) {
                return false;
            }
            if ($bloqueada->paradas()->exists()) {
                return true;
            }
            if ($origen->tipo === Extremo::GPS && $bloqueada->seleccion_intentada_en !== null) {
                return false;
            }

            // El mismo bloqueo de puntos que al crear rutas: nadie los toma entre medio.
            $listos = Punto::query()->listos()->orderBy('id')->lockForUpdate()->get();
            $tomados = RutaPunto::query()
                ->where('fecha_activa', $bloqueada->fecha_programada->format('Y-m-d'))
                ->pluck('punto_id')
                ->flip();
            $pedidos = (int) $bloqueada->seleccion_cantidad;
            $elegidos = SelectorDePuntos::elegir(
                $listos->reject(static fn (Punto $p): bool => $tomados->has($p->id))->values(),
                (string) $bloqueada->seleccion_criterio,
                $pedidos,
                (bool) $bloqueada->seleccion_priorizar_lleno,
                $origen,
                $bloqueada->destino(),
            );

            foreach ($elegidos as $i => $punto) {
                $bloqueada->paradas()->create([
                    'punto_id' => $punto->id,
                    'orden_parada' => $i + 1,
                    'estado_llenado_inicial' => $punto->estado_llenado,
                    'estado_parada' => RutaPunto::ESTADO_PENDIENTE,
                ]);
            }

            $cantidad = $elegidos->count();
            $aviso = match (true) {
                $cantidad === 0 => 'No había puntos Alto ni Lleno disponibles: la ruta quedó sin paradas.',
                $cantidad < $pedidos => "Se pidieron {$pedidos} puntos; disponibles: {$cantidad}.",
                default => null,
            };
            $bloqueada->update([
                'puntos_incluidos_count' => $cantidad,
                'total_puntos_evaluados' => $cantidad + $bloqueada->puntos_excluidos_count,
                'seleccion_intentada_en' => now(),
                'aviso_seleccion' => $aviso,
                // Sin puntos no pasa a planificada, pero el administrador debe enterarse.
                ...$cantidad === 0 && $origen->tipo === Extremo::GPS ? ['activada_en' => now()] : [],
            ]);

            AuditLog::registrar('ruta_puntos_elegidos', $actor, request(), [
                'ruta_id' => $bloqueada->id,
                'criterio' => $bloqueada->seleccion_criterio,
                'pedidos' => $pedidos,
                'elegidos' => $cantidad,
            ]);

            return $cantidad > 0;
        });
    }
}
