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

        if (isset($datos['tabla'])) {
            $hoy = DiaDeNegocio::hoy()->format('Y-m-d');
            $archivo = $exportador->generarTabla(
                $datos['tabla'],
                $datos['formato'],
                DiaDeNegocio::inicioDelDia($datos['fecha_inicio'] ?? $hoy),
                DiaDeNegocio::inicioDelDia($datos['fecha_fin'] ?? $hoy),
                $datos['filtros'] ?? [],
                $datos['orden'] ?? null,
                $datos['direccion'] ?? 'asc',
            );
            // Solo las claves de los filtros: un texto buscado puede ser un dato personal.
            $detalles = [
                'tabla' => $datos['tabla'],
                'formato' => $datos['formato'],
                'filtros' => array_keys(array_filter($datos['filtros'] ?? [], static fn (mixed $v): bool => $v !== null && $v !== '')),
            ];
        } else {
            $archivo = $exportador->generar(
                array_values($datos['conjuntos']),
                $datos['formato'],
                DiaDeNegocio::inicioDelDia($datos['fecha_inicio']),
                DiaDeNegocio::inicioDelDia($datos['fecha_fin']),
                array_values($datos['kpis'] ?? []),
            );
            $detalles = [
                'conjuntos' => $datos['conjuntos'],
                'formato' => $datos['formato'],
            ];
        }

        AuditLog::registrar('datos_exportados', $request->user(), $request, $detalles);

        return response($archivo['contenido'], 200, [
            'Content-Type' => $archivo['tipo'],
            'Content-Disposition' => "attachment; filename=\"{$archivo['nombre']}\"",
        ]);
    }
}
