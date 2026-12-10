<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Chofer;
use App\Services\Privacidad\ExportadorDeDatosDelTitular;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Derechos de acceso y portabilidad (Ley 21.719): el chofer descarga todos
 * sus datos personales en JSON, incluso con la cuenta desactivada.
 */
class DatosDelTitularController extends Controller
{
    public function misDatos(Request $request, ExportadorDeDatosDelTitular $exportador): JsonResponse
    {
        $chofer = $request->user()?->chofer;
        if (! $chofer instanceof Chofer) {
            return response()->json(['message' => 'No existe perfil de chofer asociado a esta cuenta.'], 404);
        }

        $datos = $exportador->exportar($chofer);
        AuditLog::registrar('datos_titular_exportados', $request->user(), $request, ['chofer_id' => $chofer->id]);

        $archivo = 'mis-datos-ecoruta-'.now()->format('Ymd').'.json';

        return response()
            ->json(['data' => $datos], 200, [], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
            ->header('Content-Disposition', 'attachment; filename="'.$archivo.'"')
            ->header('Cache-Control', 'no-store');
    }
}
