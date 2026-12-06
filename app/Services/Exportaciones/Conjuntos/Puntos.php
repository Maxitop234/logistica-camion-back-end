<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\Punto;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Foto actual de los puntos de reciclaje.
 *
 * @extends ConjuntoTabular<Punto>
 */
class Puntos extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Puntos';
    }

    public function columnas(): array
    {
        return ['ID', 'Nombre', 'Sector', 'Tipo', 'Dirección', 'Latitud', 'Longitud', 'Activo', 'Nivel (%)', 'Estado de llenado', 'Origen del dato', 'Última actualización', 'Sensor', 'Por revisar'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return Punto::query()->with(['sector', 'dispositivo'])->orderBy('id');
    }

    /**
     * @param  Punto  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            $registro->id,
            $registro->nombre,
            $registro->sectorResuelto(),
            $registro->tipo_punto,
            $registro->direccion,
            (float) $registro->latitud,
            (float) $registro->longitud,
            (bool) $registro->activo,
            $registro->porcentaje_llenado,
            $registro->estado_llenado ?? 'Sin medición',
            $registro->origen_actualizacion,
            Fecha::hora($registro->ultima_actualizacion_estado),
            $registro->dispositivo?->codigo_hardware,
            (bool) $registro->requiere_revision,
        ];
    }
}
