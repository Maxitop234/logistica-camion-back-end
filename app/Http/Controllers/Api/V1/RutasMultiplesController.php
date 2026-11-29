<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ruta\CrearRutasMultiplesRequest;
use App\Http\Requests\Ruta\PuntosParaRepartirRequest;
use App\Http\Resources\RutaResource;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\ParametroOperativo;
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
            'paradas_sugeridas' => (int) ParametroOperativo::catalogoResuelto()[ParametroOperativo::PARADAS_SUGERIDAS_POR_RUTA]['valor'],
            'max_paradas' => OsmRouteOptimizerService::MAX_PARADAS_POR_RUTA,
            'puntos' => $disponibles->map(static fn (Punto $p): array => [
                'id' => $p->id,
                'sector' => $p->sectorResuelto(),
                'nombre' => $p->nombre,
                'latitud' => (float) $p->latitud,
                'longitud' => (float) $p->longitud,
                'estado_llenado' => $p->estado_llenado,
                'porcentaje_llenado' => $p->porcentaje_llenado,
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
            // Sin origen no hay recorrido; sin puntos (aún por elegir) tampoco.
            if ($origen === null || $plan['puntos']->isEmpty()) {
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
            $creadas = $this->creador->crear($this->planes($request), $request->validated('fecha_programada'), $request->user());
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return RutaResource::collection(collect($creadas)->map->load(RutaController::RELACIONES))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Revalida parejas y puntos de la solicitud contra el estado actual y, si
     * algo cambió, rechaza con la lista de todo lo que cambió.
     *
     * @return list<array{chofer: Chofer, camion: Camion, puntos: Collection<int, Punto>, origen: array<string, mixed>|null, destino: array<string, mixed>|null, seleccion: array{criterio: string, cantidad: int, priorizar_lleno: bool}|null}>
     *
     * @throws RutaNoDisponible
     */
    private function planes(CrearRutasMultiplesRequest $request): array
    {
        $rutas = array_values($request->validated('rutas'));
        $ids = static fn (array $r): array => array_map(intval(...), array_values($r['punto_ids'] ?? []));
        $pedidos = collect($rutas)->flatMap($ids);
        if ($pedidos->count() !== $pedidos->unique()->count()) {
            throw new RutaNoDisponible('Un mismo punto no puede ir en dos rutas.');
        }

        $disponibles = $this->creador->puntosDisponibles($request->validated('fecha_programada'))->keyBy('id');
        $cambios = Punto::whereIn('id', $pedidos->reject(fn (int $id): bool => $disponibles->has($id)))
            ->orderBy('id')
            ->get()
            ->map(static fn (Punto $p): string => $p->nombre.' ('.match (true) {
                ! $p->activo => 'ya no está activo',
                ! $p->listoParaRecolectar() => 'ya no está en Alto o Lleno',
                default => 'quedó en otra ruta de esa fecha',
            }.')')
            ->values()
            ->all();
        $estado = $cambios === [] ? 422 : 409;

        $planes = [];
        foreach ($rutas as $ruta) {
            $chofer = Chofer::with('user')->whereKey($ruta['chofer_id'])->firstOrFail();
            $camion = Camion::query()->whereKey($ruta['camion_id'])->firstOrFail();
            try {
                $this->creador->validarPareja($chofer, $camion);
            } catch (RutaNoDisponible $e) {
                $cambios[] = "{$chofer->nombre_cifrado}: {$e->getMessage()}";
            }
            // Con puntos elegidos, la selección ya no corresponde.
            $seleccion = empty($ruta['punto_ids']) ? ($ruta['seleccion'] ?? null) : null;
            if ($seleccion !== null && $this->creador->origenPara($chofer, $ruta['origen'] ?? null) !== null) {
                $cambios[] = "{$chofer->nombre_cifrado}: ya se conoce su ubicación, revisa los puntos propuestos";
                $estado = 409;
            }
            $planes[] = [
                'chofer' => $chofer,
                'camion' => $camion,
                'puntos' => $disponibles->only($ids($ruta))->values(),
                'origen' => $ruta['origen'] ?? null,
                'destino' => $ruta['destino'] ?? null,
                'seleccion' => $seleccion === null ? null : [
                    'criterio' => (string) $seleccion['criterio'],
                    'cantidad' => (int) $seleccion['cantidad'],
                    'priorizar_lleno' => (bool) $seleccion['priorizar_lleno'],
                ],
            ];
        }

        if ($cambios !== []) {
            $resto = count($cambios) - 8;
            throw new RutaNoDisponible(
                'No se crearon las rutas. '.implode('; ', array_slice($cambios, 0, 8)).($resto > 0 ? "; y {$resto} más" : '').'.',
                $estado,
            );
        }

        return $planes;
    }
}
