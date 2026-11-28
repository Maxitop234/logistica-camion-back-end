<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Punto\AccionMasivaPuntosRequest;
use App\Services\Puntos\AccionMasivaDePuntos;
use Illuminate\Http\JsonResponse;

class AccionMasivaPuntosController extends Controller
{
    /**
     * Desactiva, reactiva, elimina o cambia el sector o tipo de varios puntos.
     */
    public function __invoke(AccionMasivaPuntosRequest $request, AccionMasivaDePuntos $acciones): JsonResponse
    {
        $datos = $request->validated();
        $simular = (bool) ($datos['simular'] ?? false);

        $resultado = $acciones->ejecutar(
            $request,
            $datos['accion'],
            array_map('intval', $datos['punto_ids']),
            sectorId: isset($datos['sector_id']) ? (int) $datos['sector_id'] : null,
            tipoPunto: $datos['tipo_punto'] ?? null,
            desactivarConHistorial: (bool) ($datos['desactivar_con_historial'] ?? false),
            simular: $simular,
        );

        return response()->json(['data' => ['accion' => $datos['accion'], 'simulado' => $simular, ...$resultado]]);
    }
}
