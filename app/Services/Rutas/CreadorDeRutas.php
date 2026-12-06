<?php

namespace App\Services\Rutas;

use App\Models\Administrador;
use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use App\Services\GpsTelemetryService;
use App\Services\OsmRouteOptimizerService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reglas y creación de rutas, comunes a la generación individual y a la
 * múltiple: parejas chofer/camión libres y coherentes, y ningún punto en dos
 * rutas activas de la misma fecha.
 */
class CreadorDeRutas
{
    public const LICENCIA_SIN_VERIFICAR = 'El chofer seleccionado no tiene la licencia de conducir verificada. Pídele que suba el PDF de su licencia y verifícala en Choferes antes de asignarle una ruta.';

    private const PUNTO_TOMADO = 'Uno de los puntos acaba de quedar en otra ruta de esa fecha. Vuelve a generar.';

    public function __construct(
        private readonly OsmRouteOptimizerService $optimizador,
        private readonly GpsTelemetryService $gps,
    ) {}

    /**
     * @throws RutaNoDisponible
     */
    public function validarPareja(Chofer $chofer, Camion $camion): void
    {
        if ($camion->estado_operativo !== 'disponible') {
            throw new RutaNoDisponible('El camión seleccionado no está disponible.');
        }
        if (! $chofer->user->is_active || ! $chofer->disponible) {
            throw new RutaNoDisponible('El chofer seleccionado no está disponible.');
        }
        if ($chofer->licencia_estado !== Chofer::LICENCIA_VERIFICADA) {
            throw new RutaNoDisponible(self::LICENCIA_SIN_VERIFICAR, 422);
        }
        if ($camion->chofer_actual_id !== null && $camion->chofer_actual_id !== $chofer->id) {
            throw new RutaNoDisponible('El camión seleccionado ya tiene otro chofer asignado.');
        }
        if (Camion::where('chofer_actual_id', $chofer->id)->where('id', '!=', $camion->id)->exists()) {
            throw new RutaNoDisponible('El chofer seleccionado ya tiene otro camión asignado.');
        }

        // Una ruta pendiente, planificada o en curso (de cualquier fecha) ocupa al chofer y al camión: el
        // chofer solo ve una ruta activa a la vez.
        $rutaDelChofer = Ruta::where('chofer_id', $chofer->id)->whereIn('estado', Ruta::ESTADOS_ACTIVOS)->latest('id')->first();
        if ($rutaDelChofer instanceof Ruta) {
            throw new RutaNoDisponible("Este chofer ya tiene la ruta #{$rutaDelChofer->id} ".$this->estadoLegible($rutaDelChofer).'. Cancélala o finalízala antes de generar otra.');
        }
        $rutaDelCamion = Ruta::where('camion_id', $camion->id)->whereIn('estado', Ruta::ESTADOS_ACTIVOS)->latest('id')->first();
        if ($rutaDelCamion instanceof Ruta) {
            throw new RutaNoDisponible("El camión ya tiene la ruta #{$rutaDelCamion->id} ".$this->estadoLegible($rutaDelCamion).'. Cancélala o finalízala antes de generar otra.');
        }
    }

    /**
     * Puntos activos en `alto` o `lleno` que no están en otra ruta activa de la fecha.
     *
     * @return Collection<int, Punto>
     */
    public function puntosDisponibles(string $fecha): Collection
    {
        $tomados = $this->puntosTomados($fecha)->flip();

        return Punto::with('sector')->where('activo', true)->orderBy('id')->get()
            ->filter(fn (Punto $p): bool => $p->entraEnRuta($fecha) && ! $tomados->has($p->id))
            ->values();
    }

    /**
     * Los `$cantidad` puntos más llenos: Lleno antes que Alto, dentro del
     * mismo nivel el mayor porcentaje y, en empate, la lectura más antigua.
     * Los puntos sin medición vigente (entran por calendario) van al final.
     *
     * @param  Collection<int, Punto>  $puntos
     * @return Collection<int, Punto>
     */
    public static function masLlenos(Collection $puntos, int $cantidad): Collection
    {
        $clave = static fn (Punto $p): array => [
            match (true) {
                $p->estado_llenado === Punto::ESTADO_LLENO && $p->estadoVigente() => 0,
                $p->estado_llenado === Punto::ESTADO_ALTO && $p->estadoVigente() => 1,
                default => 2,
            },
            $p->estadoVigente() ? -(int) $p->porcentaje_llenado : 0,
            $p->ultima_actualizacion_estado?->getTimestamp() ?? 0,
            $p->id,
        ];

        return $puntos->sort(static fn (Punto $a, Punto $b): int => $clave($a) <=> $clave($b))
            ->take($cantidad)
            ->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function puntosTomados(string $fecha): Collection
    {
        return RutaPunto::query()->where('fecha_activa', $fecha)->pluck('punto_id');
    }

    /**
     * Origen pedido para el chofer: el punto del mapa o su posición GPS
     * reciente. `null` si debe salir desde su GPS y aún no se conoce.
     *
     * @param  array<string, mixed>|null  $pedido
     */
    public function origenPara(Chofer $chofer, ?array $pedido): ?Extremo
    {
        if (isset($pedido['latitud'], $pedido['longitud']) && ($pedido['tipo'] ?? Extremo::MANUAL) === Extremo::MANUAL) {
            return Extremo::manual((float) $pedido['latitud'], (float) $pedido['longitud']);
        }
        $reciente = $this->gps->posicionReciente($chofer);

        return $reciente === null ? null : Extremo::gps($reciente->latitud, $reciente->longitud);
    }

    /**
     * Crea todas las rutas o ninguna. Las que no tienen origen conocido quedan
     * «pendientes de ubicación»: reservan sus puntos sin calcular el recorrido.
     *
     * @param  list<array{chofer: Chofer, camion: Camion, puntos: Collection<int, Punto>, origen?: array<string, mixed>|null, destino?: array<string, mixed>|null}>  $planes
     * @param  (Closure(Collection<int, Punto>): mixed)|null  $revalidar  Recibe, dentro de la transacción, los puntos
     *                                                                    disponibles y rechaza si la selección ya no vale.
     * @return list<Ruta>
     *
     * @throws RutaNoDisponible
     */
    public function crear(array $planes, string $fecha, ?User $admin, ?Closure $revalidar = null): array
    {
        foreach ($planes as $plan) {
            $this->validarPareja($plan['chofer'], $plan['camion']);
        }

        // OSRM se consulta fuera de la transacción: no debe retener bloqueos.
        $recorridos = [];
        foreach ($planes as $i => $plan) {
            $origen = $this->origenPara($plan['chofer'], $plan['origen'] ?? null);
            $destino = Extremo::destino($plan['destino'] ?? null);
            $recorridos[$i] = [
                'origen' => $origen,
                'destino' => $destino,
                'calculo' => $origen === null ? null : $this->optimizador->optimizar(
                    $plan['puntos'], $origen->latitud, $origen->longitud, now(), $destino->latitud, $destino->longitud,
                ),
            ];
        }

        $activos = Punto::where('activo', true)->count();
        $incluidos = array_sum(array_map(static fn (array $p): int => $p['puntos']->count(), $planes));
        $excluidos = max(0, $activos - Punto::with('sector')->where('activo', true)->get()->filter(fn (Punto $p): bool => $p->entraEnRuta($fecha))->count());
        $adminId = $admin !== null ? Administrador::where('user_id', $admin->id)->value('id') : null;

        try {
            return DB::transaction(function () use ($planes, $recorridos, $fecha, $admin, $adminId, $excluidos, $incluidos, $revalidar): array {
                $puntoIds = collect($planes)->flatMap(fn (array $p) => $p['puntos']->pluck('id'))->sort()->values();

                // Bloqueo en orden fijo (camiones, choferes, puntos) y reglas verificadas de nuevo.
                Camion::whereIn('id', array_map(fn (array $p): int => $p['camion']->id, $planes))->orderBy('id')->lockForUpdate()->get();
                Chofer::whereIn('id', array_map(fn (array $p): int => $p['chofer']->id, $planes))->orderBy('id')->lockForUpdate()->get();
                $bloqueados = Punto::whereIn('id', $puntoIds)->orderBy('id')->lockForUpdate()->get();

                foreach ($planes as $plan) {
                    $this->validarPareja($plan['chofer'], $plan['camion']->refresh());
                }
                if ($puntoIds->count() !== $puntoIds->unique()->count()) {
                    throw new RutaNoDisponible('Un mismo punto no puede ir en dos rutas.');
                }
                if ($this->puntosTomados($fecha)->intersect($puntoIds)->isNotEmpty()) {
                    throw new RutaNoDisponible(self::PUNTO_TOMADO, 409);
                }
                // Pudo desactivarse o bajar de nivel mientras se calculaba el recorrido.
                $sinNivel = $bloqueados->reject(fn (Punto $p): bool => $p->entraEnRuta($fecha));
                if ($sinNivel->isNotEmpty()) {
                    throw new RutaNoDisponible('Ya no entran en una ruta de esa fecha (desactivados, con nivel menor a Alto o fuera del calendario de su sector): '.$sinNivel->take(5)->pluck('nombre')->implode(', ').'. Vuelve a generar.', 409);
                }
                if ($revalidar !== null) {
                    $revalidar($this->puntosDisponibles($fecha));
                }

                $rutas = [];
                $reparto = count($planes);
                foreach ($planes as $i => $plan) {
                    ['origen' => $origen, 'destino' => $destino, 'calculo' => $calculo] = $recorridos[$i];
                    // Los puntos excluidos se reparten para que el ahorro no se cuente varias veces.
                    $excluidosDeEsta = intdiv($excluidos, $reparto) + ($i < $excluidos % $reparto ? 1 : 0);
                    $cantidad = $plan['puntos']->count();

                    $ruta = Ruta::create([
                        'camion_id' => $plan['camion']->id,
                        'chofer_id' => $plan['chofer']->id,
                        'creado_por_admin_id' => $adminId,
                        'fecha_programada' => $fecha,
                        'estado' => $calculo === null ? Ruta::ESTADO_PENDIENTE_UBICACION : Ruta::ESTADO_PLANIFICADA,
                        'total_puntos_evaluados' => $cantidad + $excluidosDeEsta,
                        'puntos_incluidos_count' => $cantidad,
                        'puntos_excluidos_count' => $excluidosDeEsta,
                        'distancia_estimada_km' => $calculo['distancia_km'] ?? 0,
                        'duracion_estimada_min' => $calculo['duracion_min'] ?? 0,
                        'encoded_polyline' => $calculo['encoded_polyline'] ?? null,
                        ...$origen?->columnas('origen') ?? ['origen_tipo' => Extremo::GPS, 'origen_nombre' => Extremo::NOMBRE_GPS],
                        ...$destino->columnas('destino'),
                    ]);

                    // Sin origen el orden es provisional y no hay tramos todavía.
                    $paradas = $calculo['paradas'] ?? $plan['puntos']->values()
                        ->map(static fn (Punto $p, int $n): array => ['punto' => $p, 'orden' => $n + 1])
                        ->all();
                    foreach ($paradas as $parada) {
                        $ruta->paradas()->create([
                            'punto_id' => $parada['punto']->id,
                            'orden_parada' => $parada['orden'],
                            'estado_llenado_inicial' => $parada['punto']->estado_llenado,
                            'estado_parada' => RutaPunto::ESTADO_PENDIENTE,
                            'distancia_tramo_km' => $parada['distancia_tramo_km'] ?? null,
                            'duracion_tramo_min' => $parada['duracion_tramo_min'] ?? null,
                            'hora_estimada_llegada' => $parada['hora_estimada_llegada'] ?? null,
                        ]);
                    }

                    AuditLog::registrar('route_generated', $admin, request(), [
                        'ruta_id' => $ruta->id,
                        'camion_id' => $ruta->camion_id,
                        'chofer_id' => $ruta->chofer_id,
                        'puntos_incluidos' => $cantidad,
                        'puntos_excluidos' => $excluidosDeEsta,
                        'rutas_en_la_misma_generacion' => $reparto,
                        'puntos_totales' => $incluidos,
                        'fuente_ruteo' => $calculo['fuente'] ?? 'pendiente',
                    ]);

                    $rutas[] = $ruta;
                }

                return $rutas;
            });
        } catch (UniqueConstraintViolationException) {
            throw new RutaNoDisponible(self::PUNTO_TOMADO, 409);
        }
    }

    private function estadoLegible(Ruta $ruta): string
    {
        return match ($ruta->estado) {
            Ruta::ESTADO_EN_CURSO => 'en curso',
            Ruta::ESTADO_PENDIENTE_UBICACION => 'pendiente de ubicación',
            default => 'planificada',
        };
    }
}
