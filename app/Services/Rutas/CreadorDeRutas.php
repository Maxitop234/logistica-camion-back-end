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
        if ($camion->chofer_actual_id !== null && $camion->chofer_actual_id !== $chofer->id) {
            throw new RutaNoDisponible('El camión seleccionado ya tiene otro chofer asignado.');
        }
        if (Camion::where('chofer_actual_id', $chofer->id)->where('id', '!=', $camion->id)->exists()) {
            throw new RutaNoDisponible('El chofer seleccionado ya tiene otro camión asignado.');
        }

        // Una ruta planificada o en curso (de cualquier fecha) ocupa al chofer y al camión: el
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

        return Punto::where('activo', true)->orderBy('id')->get()
            ->filter(fn (Punto $p): bool => $p->listoParaRecolectar() && ! $tomados->has($p->id))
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
     * Crea todas las rutas o ninguna.
     *
     * @param  list<array{chofer: Chofer, camion: Camion, puntos: Collection<int, Punto>}>  $planes
     * @param  array{latitud: float, longitud: float}|null  $origen  Solo para una ruta individual.
     * @return list<Ruta>
     *
     * @throws RutaNoDisponible
     */
    public function crear(array $planes, string $fecha, ?User $admin, ?array $origen = null): array
    {
        foreach ($planes as $plan) {
            $this->validarPareja($plan['chofer'], $plan['camion']);
        }

        // OSRM se consulta fuera de la transacción: no debe retener bloqueos.
        $optimizaciones = [];
        foreach ($planes as $i => $plan) {
            [$latitud, $longitud] = $origen !== null
                ? [$origen['latitud'], $origen['longitud']]
                : $this->gps->origenParaChofer($plan['chofer']);
            $optimizaciones[$i] = $this->optimizador->optimizar($plan['puntos'], $latitud, $longitud, now());
        }

        $activos = Punto::where('activo', true)->count();
        $incluidos = array_sum(array_map(static fn (array $p): int => $p['puntos']->count(), $planes));
        $excluidos = max(0, $activos - Punto::where('activo', true)->get()->filter->listoParaRecolectar()->count());
        $adminId = $admin !== null ? Administrador::where('user_id', $admin->id)->value('id') : null;

        try {
            return DB::transaction(function () use ($planes, $optimizaciones, $fecha, $admin, $adminId, $excluidos, $incluidos): array {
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
                $sinNivel = $bloqueados->reject->listoParaRecolectar();
                if ($sinNivel->isNotEmpty()) {
                    throw new RutaNoDisponible('Ya no están en Alto o Lleno: '.$sinNivel->take(5)->pluck('nombre')->implode(', ').'. Vuelve a generar.', 409);
                }

                $rutas = [];
                $reparto = count($planes);
                foreach ($planes as $i => $plan) {
                    $optimizacion = $optimizaciones[$i];
                    // Los puntos excluidos se reparten para que el ahorro no se cuente varias veces.
                    $excluidosDeEsta = intdiv($excluidos, $reparto) + ($i < $excluidos % $reparto ? 1 : 0);
                    $cantidad = $plan['puntos']->count();

                    $ruta = Ruta::create([
                        'camion_id' => $plan['camion']->id,
                        'chofer_id' => $plan['chofer']->id,
                        'creado_por_admin_id' => $adminId,
                        'fecha_programada' => $fecha,
                        'estado' => Ruta::ESTADO_PLANIFICADA,
                        'total_puntos_evaluados' => $cantidad + $excluidosDeEsta,
                        'puntos_incluidos_count' => $cantidad,
                        'puntos_excluidos_count' => $excluidosDeEsta,
                        'distancia_estimada_km' => $optimizacion['distancia_km'],
                        'duracion_estimada_min' => $optimizacion['duracion_min'],
                        'encoded_polyline' => $optimizacion['encoded_polyline'],
                    ]);

                    foreach ($optimizacion['paradas'] as $parada) {
                        $ruta->paradas()->create([
                            'punto_id' => $parada['punto']->id,
                            'orden_parada' => $parada['orden'],
                            'estado_llenado_inicial' => $parada['punto']->estado_llenado,
                            'estado_parada' => RutaPunto::ESTADO_PENDIENTE,
                            'distancia_tramo_km' => $parada['distancia_tramo_km'],
                            'duracion_tramo_min' => $parada['duracion_tramo_min'],
                            'hora_estimada_llegada' => $parada['hora_estimada_llegada'],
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
                        'fuente_ruteo' => $optimizacion['fuente'],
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
        return $ruta->estado === Ruta::ESTADO_EN_CURSO ? 'en curso' : 'planificada';
    }
}
