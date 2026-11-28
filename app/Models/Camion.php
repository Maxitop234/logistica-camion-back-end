<?php

namespace App\Models;

use App\Support\DiaDeNegocio;
use Database\Factories\CamionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $patente
 * @property string $marca
 * @property string $modelo
 * @property int $anio
 * @property string $capacidad_kg
 * @property string|null $rendimiento_km_l
 * @property int|null $costo_arriendo_diario
 * @property bool $arrendado
 * @property string $estado_operativo
 * @property int|null $chofer_actual_id
 * @property string|null $motivo_desactivacion
 * @property Carbon|null $desactivado_en
 * @property int|null $desactivado_por_user_id
 * @property string|null $ultima_latitud
 * @property string|null $ultima_longitud
 * @property string $velocidad_actual_kmh
 * @property Carbon|null $ultima_actualizacion_gps
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Table('camiones')]
#[Fillable([
    'patente', 'marca', 'modelo', 'anio', 'capacidad_kg', 'rendimiento_km_l', 'costo_arriendo_diario', 'arrendado',
    'estado_operativo', 'chofer_actual_id',
    'motivo_desactivacion', 'desactivado_en', 'desactivado_por_user_id',
    'ultima_latitud', 'ultima_longitud', 'velocidad_actual_kmh', 'ultima_actualizacion_gps',
])]
class Camion extends Model
{
    /** @use HasFactory<CamionFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        // Un camión propio no tiene costo de arriendo.
        static::saving(function (Camion $camion): void {
            if ($camion->arrendado === false) {
                $camion->costo_arriendo_diario = null;
            }
        });

        static::saved(function (Camion $camion): void {
            if ($camion->wasRecentlyCreated || $camion->wasChanged(['arrendado', 'costo_arriendo_diario'])) {
                $camion->registrarVigenciaDeArriendo();
            }
        });
    }

    /**
     * Cierra el período de arriendo vigente (hasta ayer) y abre uno desde hoy,
     * sin tocar los días anteriores. El primer registro rige desde siempre.
     */
    private function registrarVigenciaDeArriendo(): void
    {
        $hoy = DiaDeNegocio::hoy();
        $condicion = [
            'arrendado' => (bool) ($this->arrendado ?? true),
            'costo_diario' => $this->costo_arriendo_diario,
        ];
        $abierto = $this->arriendos()->whereNull('vigente_hasta')->first();

        if ($abierto === null) {
            $this->arriendos()->create($condicion);
        } elseif ($abierto->vigente_desde?->format('Y-m-d') === $hoy->format('Y-m-d')) {
            $abierto->update($condicion);
        } else {
            $abierto->update(['vigente_hasta' => $hoy->subDay()->format('Y-m-d')]);
            $this->arriendos()->create([...$condicion, 'vigente_desde' => $hoy->format('Y-m-d')]);
        }

        $this->unsetRelation('arriendos');
    }

    /**
     * @return HasMany<CamionArriendo, $this>
     */
    public function arriendos(): HasMany
    {
        return $this->hasMany(CamionArriendo::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'anio' => 'integer',
            'capacidad_kg' => 'decimal:2',
            'rendimiento_km_l' => 'decimal:2',
            'costo_arriendo_diario' => 'integer',
            'arrendado' => 'boolean',
            'desactivado_en' => 'datetime',
            'ultima_latitud' => 'decimal:7',
            'ultima_longitud' => 'decimal:7',
            'velocidad_actual_kmh' => 'decimal:2',
            'ultima_actualizacion_gps' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Chofer, $this>
     */
    public function choferActual(): BelongsTo
    {
        return $this->belongsTo(Chofer::class, 'chofer_actual_id');
    }

    /**
     * Ruta planificada o en curso que bloquea al camión (la más reciente).
     *
     * @return HasOne<Ruta, $this>
     */
    public function rutaActiva(): HasOne
    {
        return $this->hasOne(Ruta::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->whereIn('estado', Ruta::ESTADOS_ACTIVOS),
        );
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function desactivadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'desactivado_por_user_id');
    }
}
