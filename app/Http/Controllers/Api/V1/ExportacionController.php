<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Exportaciones\ExportarRequest;
use App\Models\AuditLog;
use App\Services\Exportaciones\ExportadorDeDatos;
use App\Support\DiaDeNegocio;
use Illuminate\Http\Response;

class ExportacionController extends Controller
{
    public function __invoke(ExportarRequest $request, ExportadorDeDatos $exportador): Response
    {
        $datos = $request->validated();
        $archivo = $exportador->generar(
            array_values($datos['conjuntos']),
            $datos['formato'],
            DiaDeNegocio::inicioDelDia($datos['fecha_inicio']),
            DiaDeNegocio::inicioDelDia($datos['fecha_fin']),
            array_values($datos['kpis'] ?? []),
        );

        AuditLog::registrar('datos_exportados', $request->user(), $request, [
            'conjuntos' => $datos['conjuntos'],
            'formato' => $datos['formato'],
        ]);

        return response($archivo['contenido'], 200, [
            'Content-Type' => $archivo['tipo'],
            'Content-Disposition' => "attachment; filename=\"{$archivo['nombre']}\"",
        ]);
    }
}
