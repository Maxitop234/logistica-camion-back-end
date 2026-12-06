<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Enums\TipoPunto;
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
    /** @var array<string, string> */
    public const ESTADOS = [
        Punto::ESTADO_VACIO => 'Vacío',
        Punto::ESTADO_BAJO => 'Bajo',
        Punto::ESTADO_MEDIO => 'Medio',
        Punto::ESTADO_ALTO => 'Alto',
        Punto::ESTADO_LLENO => 'Lleno',
        'sin_medicion' => 'Sin medición',
    ];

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

    public function usaPeriodo(): bool
    {
        return false;
    }

    public function filtros(): array
    {
        return [
            Filtro::texto('buscar', 'Nombre o dirección'),
            Filtro::sector(),
            Filtro::seleccion('tipo', 'Tipo', [TipoPunto::Condominio->value => 'Condominio', TipoPunto::Calle->value => 'Calle']),
            Filtro::seleccion('estado_llenado', 'Estado de llenado', self::ESTADOS),
            Filtro::booleano('activo', 'Activo'),
            Filtro::booleano('con_sensor', 'Con sensor'),
            Filtro::booleano('por_revisar', 'Por revisar'),
        ];
    }

    public function ordenables(): array
    {
        return ['ID' => 'id', 'Nombre' => 'nombre', 'Nivel (%)' => 'porcentaje_llenado', 'Última actualización' => 'ultima_actualizacion_estado'];
    }

    /**
     * @param  Builder<Punto>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'buscar' => $consulta->where(fn (Builder $q) => $q
                ->where('nombre', 'ilike', Filtro::patron((string) $valor))
                ->orWhere('direccion', 'ilike', Filtro::patron((string) $valor))),
            'sector' => $consulta->where('sector_id', $valor),
            'tipo' => $consulta->where('tipo_punto', $valor),
            'estado_llenado' => $valor === 'sin_medicion' ? $consulta->whereNull('estado_llenado') : $consulta->where('estado_llenado', $valor),
            'activo' => $consulta->where('activo', $valor),
            'con_sensor' => $valor ? $consulta->has('dispositivo') : $consulta->doesntHave('dispositivo'),
            'por_revisar' => $consulta->where('requiere_revision', $valor),
            default => null,
        };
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
