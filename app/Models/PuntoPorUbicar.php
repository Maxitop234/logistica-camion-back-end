<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Punto importado que todavía no tiene coordenadas.
 *
 * @property int $id
 * @property string $nombre
 * @property string|null $direccion
 * @property int|null $sector_id
 * @property string $tipo_punto
 * @property string|null $tipo_material
 * @property string|null $nota
 * @property string|null $url
 * @property string $codigo_externo
 */
#[Table('puntos_por_ubicar')]
#[Fillable(['nombre', 'direccion', 'sector_id', 'tipo_punto', 'tipo_material', 'nota', 'url', 'codigo_externo'])]
class PuntoPorUbicar extends Model
{
    /**
     * @return BelongsTo<Sector, $this>
     */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }
}
