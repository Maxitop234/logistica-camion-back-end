<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\RutaPunto;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Paradas recolectadas dentro del período, según la hora real de recolección.
 *
 * @extends ConjuntoTabular<RutaPunto>
 */
class Recolecciones extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Recolecciones';
    }

    public function columnas(): array
    {
        return ['Fecha y hora', 'Punto', 'Sector', 'Nivel al vaciar (%)', 'Ruta', 'Chofer', 'Camión', 'Enviada sin conexión', 'Observaciones'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return RutaPunto::query()
            ->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO)
            ->whereBetween('hora_real_recoleccion', [$inicio->utc(), $fin->utc()])
            ->with(['punto.sector', 'ruta.chofer', 'ruta.camion'])
            ->orderBy('hora_real_recoleccion')
            ->orderBy('id');
    }

    /**
     * @param  RutaPunto  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            Fecha::hora($registro->hora_real_recoleccion),
            $registro->punto?->nombre,
            $registro->punto?->sectorResuelto(),
            $registro->porcentaje_llenado_al_vaciar,
            $registro->ruta_id,
            $registro->ruta?->chofer->nombre_cifrado,
            $registro->ruta?->camion->patente,
            (bool) $registro->sincronizado_offline,
            $registro->observaciones,
        ];
    }
}
