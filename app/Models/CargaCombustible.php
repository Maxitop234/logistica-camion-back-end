<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Carga de combustible registrada por un chofer.
 *
 * @property int $id
 * @property string $sync_uuid
 * @property int $chofer_id
 * @property int $camion_id
 * @property int|null $ruta_id
 * @property string $tipo
 * @property float $precio_litro
 * @property int $monto
 * @property float $litros
 * @property Carbon $cargada_en
 */
#[Table('cargas_combustible')]
#[Fillable(['sync_uuid', 'chofer_id', 'camion_id', 'ruta_id', 'tipo', 'precio_litro', 'monto', 'litros', 'cargada_en'])]
class CargaCombustible extends Model
{
    /** @var array<string, string> */
    public const TIPOS = [
        'diesel' => 'Diésel',
        'gasolina_93' => 'Gasolina 93',
        'gasolina_95' => 'Gasolina 95',
        'gasolina_97' => 'Gasolina 97',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'precio_litro' => 'float',
            'monto' => 'integer',
            'litros' => 'float',
            'cargada_en' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Chofer, $this>
     */
    public function chofer(): BelongsTo
    {
        return $this->belongsTo(Chofer::class);
    }

    /**
     * @return BelongsTo<Camion, $this>
     */
    public function camion(): BelongsTo
    {
        return $this->belongsTo(Camion::class);
    }
}
