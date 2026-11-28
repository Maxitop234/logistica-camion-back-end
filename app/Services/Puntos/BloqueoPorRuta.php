<?php

namespace App\Services\Puntos;

use App\Models\Punto;
use App\Models\RutaPunto;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Mientras un punto está en una ruta planificada o en curso (y no recolectado),
 * el administrador no puede editarlo, ajustar su nivel, desactivarlo ni mover su
 * sensor. Las lecturas automáticas de los sensores no pasan por aquí.
 */
final class BloqueoPorRuta
{
    public static function motivo(Punto $punto): ?string
    {
        $parada = $punto->paradaActiva()->with('ruta.chofer')->first();

        return $parada instanceof RutaPunto
            ? "En la ruta #{$parada->ruta_id} de ({$parada->ruta->chofer->nombre_cifrado}). No se puede modificar hasta que se recolecte o se cancele la ruta."
            : null;
    }

    /**
     * Ejecuta [$accion] solo si ninguno de los puntos está en ruta, con los
     * puntos bloqueados para que una ruta nueva no se cuele entre medio.
     *
     * @template T
     *
     * @param  Closure(): T  $accion
     * @return T
     *
     * @throws HttpResponseException `409` con el motivo
     */
    public static function ejecutar(Closure $accion, ?Punto ...$puntos): mixed
    {
        return DB::transaction(function () use ($accion, $puntos): mixed {
            foreach (array_filter($puntos) as $punto) {
                Punto::query()->whereKey($punto->id)->lockForUpdate()->first();
                $motivo = self::motivo($punto);
                if ($motivo !== null) {
                    throw new HttpResponseException(response()->json(['message' => $motivo], 409));
                }
            }

            return $accion();
        });
    }
}
