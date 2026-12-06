<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Resumen de las rutas programadas en el período. Las paradas se cuentan en la
 * consulta, sin cargarlas.
 *
 * @extends ConjuntoTabular<Ruta>
 */
class Rutas extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Rutas';
    }

    public function columnas(): array
    {
        return ['Ruta', 'Fecha', 'Estado', 'Chofer', 'Camión', 'Paradas', 'Recolectadas', 'Km estimados', 'Km reales', 'Minutos estimados', 'Inicio real', 'Término real', 'Motivo de cancelación'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return Ruta::query()
            ->whereBetween('fecha_programada', [$inicio->format('Y-m-d'), $fin->format('Y-m-d')])
            ->with(['camion', 'chofer'])
            ->withCount([
                'paradas',
                'paradas as paradas_recolectadas_count' => fn (Builder $q) => $q->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO),
            ])
            ->orderBy('fecha_programada')->orderBy('id');
    }

    public function filtros(): array
    {
        return [
            Filtro::seleccion('estado', 'Estado', [Ruta::ESTADO_PENDIENTE_UBICACION => 'Pendiente de ubicación', Ruta::ESTADO_PLANIFICADA => 'Planificada', Ruta::ESTADO_EN_CURSO => 'En curso', Ruta::ESTADO_COMPLETADA => 'Completada', Ruta::ESTADO_CANCELADA => 'Cancelada']),
            Filtro::chofer(),
            Filtro::camion(),
        ];
    }

    public function ordenables(): array
    {
        return ['Ruta' => 'id', 'Fecha' => 'fecha_programada', 'Km estimados' => 'distancia_estimada_km', 'Km reales' => 'distancia_real_km'];
    }

    /**
     * @param  Builder<Ruta>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'estado' => $consulta->where('estado', $valor),
            'chofer' => $consulta->where('chofer_id', $valor),
            'camion' => $consulta->where('camion_id', $valor),
            default => null,
        };
    }

    /**
     * @param  Ruta  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            $registro->id,
            Fecha::dia($registro->fecha_programada),
            $registro->estado,
            $registro->chofer->nombre_cifrado,
            $registro->camion->patente,
            (int) $registro->getAttribute('paradas_count'),
            (int) $registro->getAttribute('paradas_recolectadas_count'),
            (float) $registro->distancia_estimada_km,
            (float) $registro->distancia_real_km,
            $registro->duracion_estimada_min,
            Fecha::hora($registro->hora_inicio_real),
            Fecha::hora($registro->hora_termino_real),
            $registro->motivo_cancelacion,
        ];
    }
}
