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
 * `planificada`. Se aplica una sola vez aunque lleguen varias posiciones a la vez.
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
     * @return bool `false` si la ruta ya no estaba pendiente.
     */
    public function activar(Ruta $ruta, Extremo $origen, ?User $actor): bool
    {
        $destino = $ruta->destino();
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
}
