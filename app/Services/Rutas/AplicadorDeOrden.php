<?php

namespace App\Services\Rutas;

use App\Models\Ruta;
use App\Models\RutaPunto;
use Illuminate\Support\Facades\DB;

final class AplicadorDeOrden
{
    /**
     * Escribe en las paradas el orden y los tramos calculados. Debe llamarse
     * dentro de una transacción.
     *
     * Son dos pasadas: la restricción única (ruta_id, orden_parada) no permite
     * intercambiar órdenes en una. La segunda va por consulta y no por el
     * modelo, que no sabe del cambio de signo y omitiría las paradas que
     * conservan su número.
     *
     * @param  array<int, array<string, mixed>>  $paradas  Paradas optimizadas.
     */
    public static function aplicar(Ruta $ruta, array $paradas): void
    {
        $ids = $ruta->paradas()->pluck('id', 'punto_id');
        $ruta->paradas()->update(['orden_parada' => DB::raw('-orden_parada')]);

        foreach ($paradas as $nueva) {
            RutaPunto::whereKey($ids[$nueva['punto']->id])->update([
                'orden_parada' => $nueva['orden'],
                'distancia_tramo_km' => $nueva['distancia_tramo_km'],
                'duracion_tramo_min' => $nueva['duracion_tramo_min'],
                'hora_estimada_llegada' => $nueva['hora_estimada_llegada'],
            ]);
        }
    }
}
