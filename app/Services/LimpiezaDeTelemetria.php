<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Borra la traza GPS más antigua que `ecoruta.gps.retencion_dias`.
 *
 * Render gratuito no tiene tareas programadas: el comando `ecoruta:limpiar-gps`
 * sirve para cron o ejecución manual, y `limpiezaLiviana()` se llama al
 * finalizar una ruta (como mucho una vez al día y en un lote acotado).
 */
class LimpiezaDeTelemetria
{
    public const TAMANO_LOTE = 5000;

    private const CLAVE_DIARIA = 'limpieza_telemetria_gps';

    /**
     * Borra en lotes lo anterior a la retención; devuelve cuántas filas eliminó.
     *
     * @param  int|null  $maximoLotes  null = hasta terminar.
     */
    public function ejecutar(?int $dias = null, ?int $maximoLotes = null): int
    {
        $dias ??= (int) config('ecoruta.gps.retencion_dias');
        if ($dias <= 0) {
            return 0;
        }

        $limite = now()->subDays($dias);
        $total = 0;
        $lotes = 0;
        do {
            $borradas = DB::delete(
                'DELETE FROM telemetria_gps WHERE id IN (SELECT id FROM telemetria_gps WHERE capturado_en < ? LIMIT ?)',
                [$limite, self::TAMANO_LOTE],
            );
            $total += $borradas;
            $lotes++;
        } while ($borradas === self::TAMANO_LOTE && ($maximoLotes === null || $lotes < $maximoLotes));

        return $total;
    }

    /**
     * Limpieza barata para el camino de una petición: una vez al día, un lote
     * y sin dejar que un error impida lo que se estaba haciendo.
     */
    public function limpiezaLiviana(): int
    {
        if (config('app.demo_mode')) {
            return 0;
        }

        try {
            if (! Cache::add(self::CLAVE_DIARIA, true, now()->addDay())) {
                return 0;
            }

            return $this->ejecutar(null, 1);
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }
}
