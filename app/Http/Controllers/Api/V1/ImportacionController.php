<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Importaciones\ImportarArchivoRequest;
use App\Models\AuditLog;
use App\Services\Importaciones\ImportadorDeArchivos;
use App\Services\Importaciones\PlantillaDeImportacion;
use App\Services\Puntos\ArchivoDeImportacionInvalido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

class ImportacionController extends Controller
{
    public function __construct(private readonly ImportadorDeArchivos $importador) {}

    /**
     * Vista previa: no guarda nada.
     */
    public function analizar(ImportarArchivoRequest $request, string $tipoImportacion): JsonResponse
    {
        $archivo = $this->archivo($request);

        try {
            $analisis = $this->importador->analizar(
                $tipoImportacion,
                $archivo->getRealPath(),
                $archivo->getClientOriginalName(),
                $request->validated('mapeo', []),
                $request->validated('sector'),
            );
        } catch (ArchivoDeImportacionInvalido $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        return response()->json(['data' => $analisis]);
    }

    public function confirmar(ImportarArchivoRequest $request, string $tipoImportacion): JsonResponse
    {
        $archivo = $this->archivo($request);

        try {
            $resultado = $this->importador->confirmar(
                $tipoImportacion,
                $archivo->getRealPath(),
                $archivo->getClientOriginalName(),
                $request->validated('mapeo', []),
                $request->validated('sector'),
                $request->boolean('geocodificar'),
            );
        } catch (ArchivoDeImportacionInvalido $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        // Solo cantidades: nunca datos personales ni contraseñas.
        AuditLog::registrar('datos_importados', $request->user(), $request, [
            'tipo' => $tipoImportacion,
            'creados' => $resultado['creados'],
            'sin_ubicacion' => $resultado['sin_ubicacion'],
            'omitidos' => $resultado['omitidos'],
        ]);

        return response()->json(['data' => $resultado]);
    }

    /**
     * Planilla vacía con los encabezados que la importación reconoce sola.
     *
     * @param  'choferes'|'camiones'|'puntos'  $tipoImportacion
     */
    public function plantilla(PlantillaDeImportacion $plantilla, string $tipoImportacion): Response
    {
        return response($plantilla->generar($tipoImportacion), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"plantilla_{$tipoImportacion}.xlsx\"",
        ]);
    }

    private function archivo(ImportarArchivoRequest $request): UploadedFile
    {
        /** @var UploadedFile */
        return $request->file('archivo');
    }
}
