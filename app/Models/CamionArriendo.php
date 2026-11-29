<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Condición de arriendo de un camión durante un período (fechas inclusivas).
 *
 * @property int $id
 * @property int $camion_id
 * @property bool $arrendado
 * @property int|null $monto
 * @property string $periodo
 * @property Carbon|null $vigente_desde
 * @property Carbon|null $vigente_hasta
 */
#[Table('camion_arriendos')]
#[Fillable(['camion_id', 'arrendado', 'monto', 'periodo', 'vigente_desde', 'vigente_hasta'])]
class CamionArriendo extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arrendado' => 'boolean',
            'monto' => 'integer',
            'vigente_desde' => 'date:Y-m-d',
            'vigente_hasta' => 'date:Y-m-d',
        ];
    }

    /**
     * Si el período cubre el día `Y-m-d`.
     */
    public function cubre(string $dia): bool
    {
        return ($this->vigente_desde === null || $this->vigente_desde->format('Y-m-d') <= $dia)
            && ($this->vigente_hasta === null || $this->vigente_hasta->format('Y-m-d') >= $dia);
    }
}
