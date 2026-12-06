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
use App\Services\Rutas\SeleccionDePuntos;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class RutasMultiplesController extends Controller
{
    public function __construct(
        private readonly CreadorDeRutas $creador,
        private readonly GpsTelemetryService $gps,
        private readonly SeleccionDePuntos $seleccion,
    ) {}

    /**
     * Cifras y puntos que se pueden repartir en la fecha.
     */
    public function disponibles(PuntosParaRepartirRequest $request): JsonResponse
    {
        $fecha = $request->validated('fecha_programada');
        $todos = Punto::with('sector')->orderBy('id')->get();
        $activos = $todos->where('activo', true);
        $listos = $activos->filter(fn (Punto $p): bool => $p->entraEnRuta($fecha));
        $disponibles = $this->creador->puntosDisponibles($fecha);
        $libres = $disponibles->pluck('id')->flip();

        // Para repartir según dónde está cada chofer, cuando se sabe.
        $recientes = [];
        $ultimas = [];
        foreach (Chofer::query()->orderBy('id')->get() as $chofer) {
            $reciente = $this->gps->posicionReciente($chofer);
            $ultima = $reciente ?? $this->gps->ultimaPosicion($chofer);
            if ($reciente !== null) {
                $recientes[] = ['chofer_id' => $chofer->id, 'latitud' => $reciente->latitud, 'longitud' => $reciente->longitud];
            }
            if ($ultima !== null) {
                $ultimas[] = [
                    'chofer_id' => $chofer->id,
                    'latitud' => $ultima->latitud,
                    'longitud' => $ultima->longitud,
                    'capturado_en' => $ultima->capturado_en->toIso8601String(),
                ];
            }
        }

        $basico = static fn (Punto $p): array => [
            'id' => $p->id,
            'nombre' => $p->nombre,
            'latitud' => (float) $p->latitud,
            'longitud' => (float) $p->longitud,
        ];

        return response()->json(['data' => [
            'origenes_gps' => $recientes,
            'ultimas_posiciones' => $ultimas,
            'activos' => $activos->count(),
            'alto' => $listos->filter(fn (Punto $p): bool => $p->motivoDeInclusion($fecha) === Punto::MOTIVO_MEDICION && $p->estado_llenado === Punto::ESTADO_ALTO)->count(),
            'lleno' => $listos->filter(fn (Punto $p): bool => $p->motivoDeInclusion($fecha) === Punto::MOTIVO_MEDICION && $p->estado_llenado === Punto::ESTADO_LLENO)->count(),
            'sin_medicion_por_calendario' => $listos->filter(fn (Punto $p): bool => $p->motivoDeInclusion($fecha) === Punto::MOTIVO_CALENDARIO)->count(),
            'en_otra_ruta' => $listos->count() - $disponibles->count(),
            'puntos' => $disponibles->map(static fn (Punto $p): array => [
                ...$basico($p),
                'tipo_punto' => $p->tipo_punto,
                'motivo' => $p->motivoDeInclusion($fecha),
                'estado_llenado' => $p->estado_llenado,
                'porcentaje_llenado' => $p->porcentaje_llenado,
                'lectura_en' => $p->ultima_actualizacion_estado?->toIso8601String(),
            ])->all(),
            // Lo que no se puede agregar a mano, con el motivo.
            'no_disponibles' => $todos->reject(fn (Punto $p): bool => $libres->has($p->id))
                ->map(static fn (Punto $p): array => [
                    ...$basico($p),
                    'motivo' => match (true) {
                        ! $p->activo => 'Punto desactivado',
                        $p->entraEnRuta($fecha) => 'Ya está en otra ruta de esa fecha',
                        $p->estadoVigente() => 'Nivel menor a Alto',
                        default => 'Sin medición y su sector no recolecta ese día',
                    },
                ])
                ->values()
                ->all(),
        ]]);
    }

    /**
     * Orden, distancia y recorrido por calles de cada ruta propuesta: no crea
     * nada. Sin origen conocido responde `pendiente_ubicacion`, sin cifras.
     */
    public function previsualizar(CrearRutasMultiplesRequest $request, OsmRouteOptimizerService $optimizador): JsonResponse
    {
        try {
            // Para una sola ruta el camión puede no tener chofer asignado todavía.
            [$planes] = $this->planes($request, exigirAsignacion: false);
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
            $this->revisarCantidades($request);
            [$planes, $pedidos] = $this->planes($request);
            // Dentro de la transacción la selección debe seguir siendo la misma.
            $confirmados = array_map(
                static fn (array $pedido, array $plan): array => [...$pedido, 'punto_ids' => array_values($plan['puntos']->pluck('id')->all())],
                $pedidos,
                $planes,
            );
            $creadas = $this->creador->crear(
                $planes,
                $request->validated('fecha_programada'),
                $request->user(),
                fn (Collection $disponibles): array => $this->seleccion->resolver($disponibles, $confirmados),
            );
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return RutaResource::collection(collect($creadas)->map->load(RutaController::RELACIONES))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Las listas automáticas indican cuántos puntos lleva cada chofer en todas
     * las rutas o en ninguna, y toda cantidad coincide con su lista.
     *
     * @throws RutaNoDisponible
     */
    private function revisarCantidades(CrearRutasMultiplesRequest $request): void
    {
        $conLista = array_filter($request->validated('rutas'), static fn (array $r): bool => isset($r['punto_ids']));
        $conCantidad = array_filter($conLista, static fn (array $r): bool => isset($r['cantidad']));
        if ($conCantidad === []) {
            return;
        }
        $sin = array_filter($conLista, static fn (array $r): bool => ! isset($r['cantidad']) && ! filter_var($r['manual'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $distintas = array_filter($conCantidad, static fn (array $r): bool => (int) $r['cantidad'] !== count($r['punto_ids']));
        if ($sin !== [] || $distintas !== []) {
            throw new RutaNoDisponible('La cantidad de puntos de cada chofer no coincide con su lista. Revisa el reparto.');
        }
    }

    /**
     * Revalida parejas y puntos de la solicitud contra el estado actual.
     *
     * @return array{
     *     0: list<array{chofer: Chofer, camion: Camion, puntos: Collection<int, Punto>, origen: array<string, mixed>|null, destino: array<string, mixed>|null}>,
     *     1: list<array{manual: bool, punto_ids: list<int>|null, cantidad: int|null, criterio: string, referencia: array{0: float, 1: float}|null}>
     * }
     *
     * @throws RutaNoDisponible
     */
    private function planes(CrearRutasMultiplesRequest $request, bool $exigirAsignacion = true): array
    {
        $planes = [];
        $pedidos = [];
        foreach (array_values($request->validated('rutas')) as $ruta) {
            $chofer = Chofer::with('user')->whereKey($ruta['chofer_id'])->firstOrFail();
            $camion = Camion::query()->whereKey($ruta['camion_id'])->firstOrFail();
            if ($exigirAsignacion && $camion->chofer_actual_id !== $chofer->id) {
                throw new RutaNoDisponible("El camión {$camion->patente} no está asignado a ese chofer.");
            }
            $this->creador->validarPareja($chofer, $camion);

            $pedidos[] = $this->seleccion->pedido($chofer, $ruta);
            $planes[] = [
                'chofer' => $chofer,
                'camion' => $camion,
                'origen' => $ruta['origen'] ?? null,
                'destino' => $ruta['destino'] ?? null,
            ];
        }

        $puntos = $this->seleccion->resolver($this->creador->puntosDisponibles($request->validated('fecha_programada')), $pedidos);
        foreach ($planes as $i => $plan) {
            $planes[$i]['puntos'] = $puntos[$i];
        }

        return [$planes, $pedidos];
    }
}
