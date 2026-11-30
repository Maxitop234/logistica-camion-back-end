<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ruta\CrearRutasMultiplesRequest;
use App\Http\Requests\Ruta\PuntosParaRepartirRequest;
use App\Http\Resources\RutaResource;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Services\GpsTelemetryService;
use App\Services\OsmRouteOptimizerService;
use App\Services\Rutas\CreadorDeRutas;
use App\Services\Rutas\Extremo;
use App\Services\Rutas\RutaNoDisponible;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class RutasMultiplesController extends Controller
{
    public function __construct(
        private readonly CreadorDeRutas $creador,
        private readonly GpsTelemetryService $gps,
    ) {}

    /**
     * Cifras y puntos que se pueden repartir en la fecha.
     */
    public function disponibles(PuntosParaRepartirRequest $request): JsonResponse
    {
        $activos = Punto::where('activo', true)->get();
        $listos = $activos->filter->listoParaRecolectar();
        $disponibles = $this->creador->puntosDisponibles($request->validated('fecha_programada'));

        // Para repartir según dónde está cada chofer, cuando se sabe.
        $origenes = Chofer::query()->orderBy('id')->get()
            ->map(function (Chofer $chofer): ?array {
                $posicion = $this->gps->posicionReciente($chofer);

                return $posicion === null ? null : [
                    'chofer_id' => $chofer->id,
                    'latitud' => $posicion->latitud,
                    'longitud' => $posicion->longitud,
                ];
            })
            ->filter()
            ->values();

        return response()->json(['data' => [
            'origenes_gps' => $origenes,
            'activos' => $activos->count(),
            'alto' => $listos->where('estado_llenado', Punto::ESTADO_ALTO)->count(),
            'lleno' => $listos->where('estado_llenado', Punto::ESTADO_LLENO)->count(),
            'en_otra_ruta' => $listos->count() - $disponibles->count(),
            'puntos' => $disponibles->map(static fn (Punto $p): array => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'latitud' => (float) $p->latitud,
                'longitud' => (float) $p->longitud,
                'estado_llenado' => $p->estado_llenado,
                'porcentaje_llenado' => $p->porcentaje_llenado,
                'lectura_en' => $p->ultima_actualizacion_estado?->toIso8601String(),
            ])->all(),
        ]]);
    }

    /**
     * Orden, distancia y recorrido por calles de cada ruta propuesta: no crea
     * nada. Sin origen conocido responde `pendiente_ubicacion`, sin cifras.
     */
    public function previsualizar(CrearRutasMultiplesRequest $request, OsmRouteOptimizerService $optimizador): JsonResponse
    {
        try {
            $planes = $this->planes($request);
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return response()->json(['data' => ['rutas' => array_map(function (array $plan) use ($optimizador): array {
            $origen = $this->creador->origenPara($plan['chofer'], $plan['origen']);
            if ($origen === null) {
                return [
                    'chofer_id' => $plan['chofer']->id,
                    'pendiente_ubicacion' => true,
                    'punto_ids' => $plan['puntos']->pluck('id')->all(),
                    'distancia_km' => null,
                    'duracion_min' => null,
                    'encoded_polyline' => null,
                    'fuente' => null,
                ];
            }
            $destino = Extremo::destino($plan['destino']);
            $ruta = $optimizador->optimizar(
                $plan['puntos'], $origen->latitud, $origen->longitud, now(), $destino->latitud, $destino->longitud,
            );

            return [
                'chofer_id' => $plan['chofer']->id,
                'pendiente_ubicacion' => false,
                'punto_ids' => array_values(array_map(static fn (array $parada): int => $parada['punto']->id, $ruta['paradas'])),
                'distancia_km' => $ruta['distancia_km'],
                'duracion_min' => $ruta['duracion_min'],
                'encoded_polyline' => $ruta['encoded_polyline'],
                'fuente' => $ruta['fuente'],
            ];
        }, $planes)]]);
    }

    /**
     * Crea una ruta por chofer con los puntos confirmados (todas o ninguna).
     */
    public function store(CrearRutasMultiplesRequest $request): JsonResponse
    {
        try {
            $conCantidad = $this->revisarCantidades($request);
            $creadas = $this->creador->crear($this->planes($request), $request->validated('fecha_programada'), $request->user(), $conCantidad);
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return RutaResource::collection(collect($creadas)->map->load(RutaController::RELACIONES))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Si la solicitud indica cuántos puntos lleva cada chofer, deben venir en
     * todas las rutas y coincidir con los puntos enviados.
     *
     * @return bool `true` si trae cantidades (y rige la regla de los más llenos).
     *
     * @throws RutaNoDisponible
     */
    private function revisarCantidades(CrearRutasMultiplesRequest $request): bool
    {
        $rutas = array_values($request->validated('rutas'));
        $con = array_filter($rutas, static fn (array $r): bool => isset($r['cantidad']));
        if ($con === []) {
            return false;
        }
        $distintas = array_filter($con, static fn (array $r): bool => (int) $r['cantidad'] !== count($r['punto_ids']));
        if (count($con) !== count($rutas) || $distintas !== []) {
            throw new RutaNoDisponible('La cantidad de puntos de cada chofer no coincide con su lista. Revisa el reparto.');
        }

        return true;
    }

    /**
     * Revalida parejas y puntos de la solicitud contra el estado actual.
     *
     * @return list<array{chofer: Chofer, camion: Camion, puntos: Collection<int, Punto>, origen: array<string, mixed>|null, destino: array<string, mixed>|null}>
     *
     * @throws RutaNoDisponible
     */
    private function planes(CrearRutasMultiplesRequest $request): array
    {
        $rutas = array_values($request->validated('rutas'));
        $pedidos = collect($rutas)->flatMap(fn (array $r): array => array_map(intval(...), array_values($r['punto_ids'])));
        if ($pedidos->count() !== $pedidos->unique()->count()) {
            throw new RutaNoDisponible('Un mismo punto no puede ir en dos rutas.');
        }

        $disponibles = $this->creador->puntosDisponibles($request->validated('fecha_programada'))->keyBy('id');
        $perdidos = $pedidos->reject(fn (int $id): bool => $disponibles->has($id));
        if ($perdidos->isNotEmpty()) {
            $nombres = Punto::whereIn('id', $perdidos)->orderBy('id')->limit(5)->pluck('nombre')->implode(', ');
            throw new RutaNoDisponible("Algún punto ya no está disponible para esa fecha: {$nombres}. Revisa el reparto actualizado.", 409);
        }

        return array_map(function (array $ruta) use ($disponibles): array {
            $chofer = Chofer::with('user')->whereKey($ruta['chofer_id'])->firstOrFail();
            $camion = Camion::query()->whereKey($ruta['camion_id'])->firstOrFail();
            if ($camion->chofer_actual_id !== $chofer->id) {
                throw new RutaNoDisponible("El camión {$camion->patente} no está asignado a ese chofer.");
            }
            $this->creador->validarPareja($chofer, $camion);

            return [
                'chofer' => $chofer,
                'camion' => $camion,
                'puntos' => $disponibles->only(array_map(intval(...), array_values($ruta['punto_ids'])))->values(),
                'origen' => $ruta['origen'] ?? null,
                'destino' => $ruta['destino'] ?? null,
            ];
        }, $rutas);
    }
}
