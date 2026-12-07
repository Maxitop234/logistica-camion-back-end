<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * PDF de la licencia de un chofer, guardado cifrado (cifrado de Laravel) en la
 * base de datos: el disco de Render se borra al reiniciar.
 *
 * @property int $id
 * @property int $chofer_id
 * @property string $contenido Binario del PDF; el cast `encrypted` lo cifra al guardar.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Table('licencias_archivos')]
#[Fillable(['chofer_id', 'contenido'])]
class LicenciaArchivo extends Model
{
    protected function casts(): array
    {
        return ['contenido' => 'encrypted'];
    }

    /**
     * @return BelongsTo<Chofer, $this>
     */
    public function chofer(): BelongsTo
    {
        return $this->belongsTo(Chofer::class);
    }
}
