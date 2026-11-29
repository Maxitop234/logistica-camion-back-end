<?php

namespace App\Services\Rutas;

use App\Models\Punto;
use App\Services\GpsTelemetryService;
use Illuminate\Support\Collection;

/**
 * Elige los puntos de una ruta según un criterio, con distancias en línea
 * recta. Aplica las mismas reglas que la vista previa del panel.
 */
final class SelectorDePuntos
{
    public const CERCANOS = 'cercanos';

    public const ZONA_LEJANA = 'zona_lejana';

    public const EN_CAMINO = 'en_camino';

    public const CRITERIOS = [self::CERCANOS, self::ZONA_LEJANA, self::EN_CAMINO];

    /**
     * - `cercanos`: los más cercanos al origen.
     * - `zona_lejana`: el más lejano del origen y sus vecinos más cercanos.
     * - `en_camino`: los de menor desvío en el trayecto origen → destino.
     *
     * Con `$priorizarLleno` los puntos llenos van antes que los altos.
     *
     * @param  Collection<int, Punto>  $puntos
     * @return Collection<int, Punto> en el orden en que se eligieron
     */
    public static function elegir(
        Collection $puntos,
        string $criterio,
        int $cantidad,
        bool $priorizarLleno,
        Extremo $origen,
        Extremo $destino,
    ): Collection {
        $gps = new GpsTelemetryService;
        $metros = static fn (float $lat, float $lng, Punto $p): float => $gps->haversineMetros(
            $lat, $lng, (float) $p->latitud, (float) $p->longitud,
        );
        $libres = $puntos->keyBy('id')->all();
        $elegidos = [];
        $semilla = null;

        while (count($elegidos) < $cantidad && $libres !== []) {
            $mejor = null;
            $clave = null;
            foreach ($libres as $p) {
                $puntaje = match (true) {
                    $criterio === self::EN_CAMINO => $metros($origen->latitud, $origen->longitud, $p)
                        + $metros($destino->latitud, $destino->longitud, $p),
                    $criterio !== self::ZONA_LEJANA => $metros($origen->latitud, $origen->longitud, $p),
                    $semilla === null => -$metros($origen->latitud, $origen->longitud, $p),
                    default => $metros((float) $semilla->latitud, (float) $semilla->longitud, $p),
                };
                $actual = [$priorizarLleno && $p->estado_llenado !== Punto::ESTADO_LLENO ? 1 : 0, $puntaje, $p->id];
                if ($clave === null || $actual < $clave) {
                    $clave = $actual;
                    $mejor = $p;
                }
            }
            $semilla ??= $mejor;
            $elegidos[] = $mejor;
            unset($libres[$mejor->id]);
        }

        return collect($elegidos);
    }
}
