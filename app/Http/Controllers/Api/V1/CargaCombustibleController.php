<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Combustible\StoreCargaCombustibleRequest;
use App\Http\Resources\CargaCombustibleResource;
use App\Models\Camion;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\Ruta;
use App\Support\DiaDeNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

class CargaCombustibleController extends Controller
{
    /**
     * Registra una carga del chofer. Es idempotente por `sync_uuid` (cola offline).
     */
    public function store(StoreCargaCombustibleRequest $request): JsonResponse
    {
        $chofer = $request->user()->chofer;
        if (! $chofer instanceof Chofer) {
            return response()->json(['message' => 'No existe perfil de chofer asociado a esta cuenta.'], 404);
        }

        $datos = $request->validated();
        $existente = CargaCombustible::where('sync_uuid', $datos['sync_uuid'])->first();
        if ($existente !== null) {
            return $existente->chofer_id === $chofer->id
                ? (new CargaCombustibleResource($existente))->response()
                : response()->json(['message' => 'Este registro ya fue enviado por otra cuenta.'], 409);
        }

        $cargadaEn = Carbon::parse($datos['cargada_en'])->utc();
        // Camión de la ruta del día de la carga; si no hay, el asignado.
        $ruta = Ruta::query()
            ->where('chofer_id', $chofer->id)
            ->whereDate('fecha_programada', DiaDeNegocio::fecha($cargadaEn))
            ->where('estado', '!=', Ruta::ESTADO_CANCELADA)
            ->latest('id')
            ->first();
        $camionId = $ruta->camion_id ?? Camion::where('chofer_actual_id', $chofer->id)->value('id');

        if ($camionId === null) {
            return response()->json(['message' => 'No tienes un camión asignado: pide al administrador que te asigne uno.'], 422);
        }

        $carga = CargaCombustible::createOrFirst(['sync_uuid' => $datos['sync_uuid']], [
            'chofer_id' => $chofer->id,
            'camion_id' => $camionId,
            'ruta_id' => $ruta?->id,
            'tipo' => $datos['tipo'],
            'precio_litro' => $datos['precio_litro'],
            'monto' => $datos['monto'],
            'litros' => round($datos['monto'] / $datos['precio_litro'], 3),
            'cargada_en' => $cargadaEn,
        ]);

        return (new CargaCombustibleResource($carga))->response()->setStatusCode(201);
    }

    /**
     * Últimas cargas de un camión, para el panel.
     */
    public function porCamion(Camion $camion): AnonymousResourceCollection
    {
        return CargaCombustibleResource::collection(
            CargaCombustible::query()
                ->where('camion_id', $camion->id)
                ->with('chofer')
                ->orderByDesc('cargada_en')
                ->limit(100)
                ->get()
        );
    }
}
