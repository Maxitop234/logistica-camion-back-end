<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Deber de información de la Ley 21.719: el aviso es público y cada
 * usuario acusa recibo de la versión vigente antes de operar.
 */
class AvisoPrivacidadController extends Controller
{
    public function mostrar(): JsonResponse
    {
        return response()->json(['data' => [
            'version' => (string) config('privacidad.version'),
            'titulo' => config('privacidad.titulo'),
            'responsable' => config('privacidad.responsable'),
            'contacto' => config('privacidad.contacto'),
            'secciones' => config('privacidad.secciones'),
        ]]);
    }

    public function acusar(Request $request): JsonResponse
    {
        $vigente = (string) config('privacidad.version');
        $request->validate([
            'version' => ['required', 'string', 'in:'.$vigente],
        ], [
            'version.in' => 'El aviso de privacidad cambió. Vuelve a leerlo antes de continuar.',
        ]);

        $user = $request->user();
        if ($user->avisoPrivacidadPendiente()) {
            $user->update([
                'aviso_privacidad_version' => $vigente,
                'aviso_privacidad_acusado_en' => now(),
            ]);
            AuditLog::registrar('aviso_privacidad_acusado', $user, $request, ['version' => $vigente]);
        }

        return response()->json(['data' => [
            'version' => $user->aviso_privacidad_version,
            'acusado_en' => $user->aviso_privacidad_acusado_en?->toIso8601String(),
        ]]);
    }
}
