<?php

namespace App\Models;

use App\Enums\PeriodoDeArriendo;
use App\Support\DiaDeNegocio;
use Carbon\CarbonImmutable;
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
 * @property int|null $arriendo_monto
 * @property string $arriendo_periodo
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
    'patente', 'marca', 'modelo', 'anio', 'capacidad_kg', 'rendimiento_km_l', 'arriendo_monto', 'arriendo_periodo', 'arrendado',
    'estado_operativo', 'chofer_actual_id',
    'motivo_desactivacion', 'desactivado_en', 'desactivado_por_user_id',
    'ultima_latitud', 'ultima_longitud', 'velocidad_actual_kmh', 'ultima_actualizacion_gps',
])]
class Camion extends Model
{
    /** @use HasFactory<CamionFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = ['arriendo_periodo' => 'dia'];

    protected static function booted(): void
    {
        // Un camión propio no tiene costo de arriendo.
        static::saving(function (Camion $camion): void {
            if ($camion->arrendado === false) {
                $camion->arriendo_monto = null;
                $camion->arriendo_periodo = PeriodoDeArriendo::Dia->value;
            }
        });

        static::saved(function (Camion $camion): void {
            if ($camion->wasRecentlyCreated || $camion->wasChanged(['arrendado', 'arriendo_monto', 'arriendo_periodo', 'estado_operativo'])) {
                $camion->registrarVigenciaDeArriendo();
            }
        });
    }

    /**
     * Deja en el historial la condición que rige desde hoy. Un camión dado de
     * baja figura como no arrendado, para que no sume costo mientras dure.
     */
    private function registrarVigenciaDeArriendo(): void
    {
        $hoy = DiaDeNegocio::hoy()->format('Y-m-d');
        $sinArriendo = ['arrendado' => false, 'monto' => null, 'periodo' => PeriodoDeArriendo::Dia->value];
        $arrendado = (bool) ($this->arrendado ?? true) && $this->estado_operativo !== 'inactivo';

        // Al reactivar, el tramo desde la baja queda registrado aunque la baja
        // sea anterior a que el historial guardara las bajas.
        $baja = $this->getOriginal('desactivado_en');
        if ($this->getOriginal('estado_operativo') === 'inactivo' && $this->estado_operativo !== 'inactivo' && $baja !== null) {
            $this->abrirVigencia($sinArriendo, DiaDeNegocio::fecha($baja));
        }

        $this->abrirVigencia($arrendado
            ? ['arrendado' => true, 'monto' => $this->arriendo_monto, 'periodo' => $this->arriendo_periodo]
            : $sinArriendo, $hoy);

        $this->unsetRelation('arriendos');
    }

    /**
     * Cierra el período vigente (hasta el día anterior) y abre otro desde
     * [$desde], sin tocar los días previos. El primer registro rige desde siempre.
     *
     * @param  array{arrendado: bool, monto: int|null, periodo: string}  $condicion
     */
    private function abrirVigencia(array $condicion, string $desde): void
    {
        $abierto = $this->arriendos()->whereNull('vigente_hasta')->first();

        if ($abierto === null) {
            $this->arriendos()->create($condicion);

            return;
        }

        if ($abierto->arrendado === $condicion['arrendado'] && $abierto->monto === $condicion['monto'] && $abierto->periodo === $condicion['periodo']) {
            return;
        }

        if ($abierto->vigente_desde !== null && $abierto->vigente_desde->format('Y-m-d') >= $desde) {
            $abierto->update($condicion);

            return;
        }

        $abierto->update(['vigente_hasta' => CarbonImmutable::parse($desde)->subDay()->format('Y-m-d')]);
        $this->arriendos()->create([...$condicion, 'vigente_desde' => $desde]);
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
            'arriendo_monto' => 'integer',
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
