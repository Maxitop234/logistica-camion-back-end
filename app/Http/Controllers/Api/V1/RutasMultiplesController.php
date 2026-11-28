<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ruta\CrearRutasMultiplesRequest;
use App\Http\Requests\Ruta\PrevisualizarRutasRequest;
use App\Http\Resources\RutaResource;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Services\Rutas\CreadorDeRutas;
use App\Services\Rutas\RepartidorDePuntos;
use App\Services\Rutas\RutaNoDisponible;
use Illuminate\Http\JsonResponse;

class RutasMultiplesController extends Controller
{
    public function __construct(private readonly CreadorDeRutas $creador) {}

    /**
     * Propuesta de reparto: no crea nada.
     */
    public function previsualizar(PrevisualizarRutasRequest $request, RepartidorDePuntos $repartidor): JsonResponse
    {
        $parejas = [];
        try {
            foreach ($request->validated('asignaciones') as $a) {
                $chofer = Chofer::with('user')->whereKey($a['chofer_id'])->firstOrFail();
                $camion = Camion::query()->whereKey($a['camion_id'])->firstOrFail();
                $this->creador->validarPareja($chofer, $camion);
                $parejas[] = [$chofer, $camion];
            }
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        $disponibles = $this->creador->puntosDisponibles($request->validated('fecha_programada'));
        if ($disponibles->isEmpty()) {
            return response()->json(['message' => 'No hay puntos en estado alto o lleno sin ruta para esa fecha.'], 422);
        }

        $reparto = $repartidor->repartir($disponibles, count($parejas), (int) $request->validated('max_puntos'));
        $resumen = static fn (Punto $p): array => [
            'id' => $p->id,
            'nombre' => $p->nombre,
            'latitud' => (float) $p->latitud,
            'longitud' => (float) $p->longitud,
            'estado_llenado' => $p->estado_llenado,
            'porcentaje_llenado' => $p->porcentaje_llenado,
        ];

        return response()->json(['data' => [
            'rutas' => array_map(static fn (array $pareja, array $grupo): array => [
                'chofer_id' => $pareja[0]->id,
                'chofer' => $pareja[0]->nombre_cifrado,
                'camion_id' => $pareja[1]->id,
                'patente' => $pareja[1]->patente,
                'puntos' => array_map($resumen, $grupo),
            ], $parejas, $reparto['grupos']),
            'sin_asignar' => array_map($resumen, $reparto['sin_asignar']),
        ]]);
    }

    /**
     * Crea una ruta por chofer con los puntos confirmados (todas o ninguna).
     */
    public function store(CrearRutasMultiplesRequest $request): JsonResponse
    {
        $fecha = $request->validated('fecha_programada');
        $disponibles = $this->creador->puntosDisponibles($fecha)->keyBy('id');

        $planes = [];
        foreach (array_values($request->validated('rutas')) as $ruta) {
            $ids = array_map(intval(...), array_values($ruta['punto_ids']));
            if (array_filter($ids, fn (int $id): bool => ! $disponibles->has($id)) !== []) {
                return response()->json(['message' => 'Algún punto ya no está disponible para esa fecha. Vuelve a generar la vista previa.'], 409);
            }
            if (count($ids) !== count(array_unique($ids))) {
                return response()->json(['message' => 'Un mismo punto no puede ir dos veces.'], 422);
            }
            $planes[] = [
                'chofer' => Chofer::with('user')->whereKey($ruta['chofer_id'])->firstOrFail(),
                'camion' => Camion::query()->whereKey($ruta['camion_id'])->firstOrFail(),
                'puntos' => $disponibles->only($ids)->values(),
            ];
        }

        try {
            $creadas = $this->creador->crear($planes, $fecha, $request->user());
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return RutaResource::collection(collect($creadas)->map->load(RutaController::RELACIONES))
            ->response()
            ->setStatusCode(201);
    }
}
