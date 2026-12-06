<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\LecturaPunto;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Lecturas de nivel de los puntos (sensor, chofer o manual) en el período.
 *
 * @extends ConjuntoTabular<LecturaPunto>
 */
class Lecturas extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Lecturas';
    }

    public function columnas(): array
    {
        return ['Fecha y hora', 'Punto', 'Sector', 'Origen', 'Distancia (cm)', 'Nivel (%)', 'Estado', 'Batería (V)', 'Señal (dBm)'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return LecturaPunto::query()
            ->whereBetween('medido_en', [$inicio->utc(), $fin->utc()])
            ->with('punto.sector')
            ->orderBy('medido_en')->orderBy('id');
    }

    /**
     * @param  LecturaPunto  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            Fecha::hora($registro->medido_en),
            $registro->punto?->nombre,
            $registro->punto?->sectorResuelto(),
            $registro->origen,
            $registro->distancia_cm !== null ? (float) $registro->distancia_cm : null,
            $registro->porcentaje_llenado,
            $registro->estado_llenado,
            $registro->bateria_voltaje !== null ? (float) $registro->bateria_voltaje : null,
            $registro->rssi_dbm,
        ];
    }
}
