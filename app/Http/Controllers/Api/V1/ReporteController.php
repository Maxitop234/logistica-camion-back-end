<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reportes\ConsultarReporteRequest;
use App\Services\Reportes\ConsultorDeReportes;
use Illuminate\Http\JsonResponse;

class ReporteController extends Controller
{
    public function __construct(private readonly ConsultorDeReportes $reportes) {}

    /**
     * Tablas que se pueden consultar, con sus columnas, filtros y orden.
     */
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->reportes->catalogo()]);
    }

    public function show(ConsultarReporteRequest $request): JsonResponse
    {
        $datos = $request->validated();

        return response()->json($this->reportes->pagina(
            $request->clave(),
            $datos['fecha_inicio'] ?? null,
            $datos['fecha_fin'] ?? null,
            $datos['filtros'] ?? [],
            $datos['orden'] ?? null,
            $datos['direccion'] ?? 'asc',
            (int) ($datos['pagina'] ?? 1),
            (int) ($datos['por_pagina'] ?? ConsultorDeReportes::POR_PAGINA),
        ));
    }
}
