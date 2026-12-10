<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registra en `audit_logs` las consultas exitosas a datos personales
 * (Ley 21.719): quién consultó qué recurso, desde qué IP y cuándo.
 *
 * Uso: `->middleware('auditar:chofer_consultado')`. El segundo parámetro
 * opcional es la ventana en segundos para no repetir el mismo registro
 * (mismo usuario, acción y recurso); por defecto la de
 * `ecoruta.auditoria.ventana_acceso_segundos`, y `0` registra cada consulta.
 * Los detalles guardan solo identificadores, nunca los datos consultados.
 */
class AuditarAccesoDatosPersonales
{
    public function handle(Request $request, Closure $next, string $accion, ?string $ventanaSegundos = null): Response
    {
        $respuesta = $next($request);

        $user = $request->user();
        if ($user === null || $respuesta->getStatusCode() >= 400) {
            return $respuesta;
        }

        $detalles = $this->identificadores($request);
        $ventana = $ventanaSegundos !== null
            ? max(0, (int) $ventanaSegundos)
            : max(0, (int) config('ecoruta.auditoria.ventana_acceso_segundos'));

        if ($ventana > 0) {
            $clave = 'auditoria-acceso:'.$user->id.':'.$accion.':'.hash('sha256', (string) json_encode($detalles));
            if (! Cache::add($clave, true, $ventana)) {
                return $respuesta;
            }
        }

        AuditLog::registrar($accion, $user, $request, $detalles);

        return $respuesta;
    }

    /**
     * Identificadores del recurso consultado: parámetros de la ruta (ids o
     * claves de tabla) y, si los hay, los filtros de fecha.
     *
     * @return array<string, mixed>
     */
    private function identificadores(Request $request): array
    {
        $detalles = [];
        foreach ($request->route()?->parameters() ?? [] as $nombre => $valor) {
            $detalles[$nombre] = $valor instanceof Model ? $valor->getKey() : (is_scalar($valor) ? $valor : null);
        }

        foreach (['fecha_inicio', 'fecha_fin'] as $filtro) {
            if (is_string($request->query($filtro))) {
                $detalles[$filtro] = $request->query($filtro);
            }
        }

        return $detalles;
    }
}
