<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\LecturaPunto;
use App\Models\Punto;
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

    public function filtros(): array
    {
        return [
            Filtro::texto('punto', 'Punto'),
            Filtro::seleccion('origen', 'Origen', [Punto::ORIGEN_SENSOR_IOT => 'Sensor', Punto::ORIGEN_CHOFER => 'Chofer', Punto::ORIGEN_MANUAL => 'Manual', Punto::ORIGEN_RECOLECCION => 'Recolección']),
            Filtro::seleccion('estado_llenado', 'Estado', array_diff_key(Puntos::ESTADOS, ['sin_medicion' => true])),
        ];
    }

    public function ordenables(): array
    {
        return ['Fecha y hora' => 'medido_en', 'Nivel (%)' => 'porcentaje_llenado'];
    }

    /**
     * @param  Builder<LecturaPunto>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'punto' => $consulta->whereHas('punto', fn (Builder $q) => $q->where('nombre', 'ilike', Filtro::patron((string) $valor))),
            'origen' => $consulta->where('origen', $valor),
            'estado_llenado' => $consulta->where('estado_llenado', $valor),
            default => null,
        };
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
