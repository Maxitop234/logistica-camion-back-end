<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Importaciones\UbicarPuntoRequest;
use App\Http\Resources\PuntoResource;
use App\Models\Punto;
use App\Models\PuntoPorUbicar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Puntos importados «Sin ubicación».
 */
class PuntoPorUbicarController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => PuntoPorUbicar::query()->with('sector')->orderBy('id')->get()->map(fn (PuntoPorUbicar $p): array => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                'direccion' => $p->direccion,
                'sector' => $p->sector?->nombre,
                'url' => $p->url,
            ])->all(),
        ]);
    }

    /**
     * Crea el punto real con la ubicación elegida en el mapa.
     */
    public function ubicar(UbicarPuntoRequest $request, PuntoPorUbicar $pendiente): JsonResponse
    {
        $punto = DB::transaction(function () use ($request, $pendiente): Punto {
            $bloqueado = PuntoPorUbicar::query()->lockForUpdate()->findOrFail($pendiente->id);
            $latitud = (float) $request->validated('latitud');
            $longitud = (float) $request->validated('longitud');
            $punto = Punto::create([
                'nombre' => $bloqueado->nombre,
                'nombre_automatico' => false,
                'direccion' => $bloqueado->direccion ?? sprintf('%.7f, %.7f', $latitud, $longitud),
                'tipo_punto' => $bloqueado->tipo_punto,
                'sector_id' => $bloqueado->sector_id,
                'tipo_material' => $bloqueado->tipo_material,
                'nota' => $bloqueado->nota,
                'latitud' => $latitud,
                'longitud' => $longitud,
                'fuente_ubicacion' => Punto::FUENTE_MANUAL,
                'requiere_revision' => $bloqueado->sector_id === null,
                'codigo_externo' => $bloqueado->codigo_externo,
                'activo' => true,
            ]);
            $bloqueado->delete();

            return $punto;
        });

        return (new PuntoResource($punto->fresh()))->response()->setStatusCode(201);
    }

    public function destroy(PuntoPorUbicar $pendiente): Response
    {
        $pendiente->delete();

        return response()->noContent();
    }
}
