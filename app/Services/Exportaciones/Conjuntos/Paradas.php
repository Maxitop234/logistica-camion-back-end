<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\RutaPunto;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Paradas de las rutas programadas en el período, en el orden de cada ruta.
 *
 * @extends ConjuntoTabular<RutaPunto>
 */
class Paradas extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Paradas';
    }

    public function columnas(): array
    {
        return ['Ruta', 'Fecha', 'Orden', 'Punto', 'Sector', 'Estado', 'Estado inicial', 'Nivel al vaciar (%)', 'Llegada estimada', 'Recolectado el', 'Observaciones'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return RutaPunto::query()
            ->select('ruta_puntos.*')
            ->join('rutas', 'rutas.id', '=', 'ruta_puntos.ruta_id')
            ->whereBetween('rutas.fecha_programada', [$inicio->format('Y-m-d'), $fin->format('Y-m-d')])
            ->with(['ruta', 'punto.sector'])
            ->orderBy('rutas.fecha_programada')
            ->orderBy('rutas.id')
            ->orderBy('ruta_puntos.orden_parada')
            ->orderBy('ruta_puntos.id');
    }

    public function filtros(): array
    {
        return [
            Filtro::seleccion('estado', 'Estado', Recolecciones::ESTADOS_PARADA),
            Filtro::sector(),
            Filtro::chofer(),
            Filtro::camion(),
        ];
    }

    public function ordenables(): array
    {
        return ['Recolectado el' => 'ruta_puntos.hora_real_recoleccion', 'Nivel al vaciar (%)' => 'ruta_puntos.porcentaje_llenado_al_vaciar'];
    }

    /**
     * @param  Builder<RutaPunto>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'estado' => $consulta->where('ruta_puntos.estado_parada', $valor),
            'sector' => $consulta->whereHas('punto', fn (Builder $q) => $q->where('sector_id', $valor)),
            'chofer' => $consulta->where('rutas.chofer_id', $valor),
            'camion' => $consulta->where('rutas.camion_id', $valor),
            default => null,
        };
    }

    /**
     * @param  RutaPunto  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            $registro->ruta_id,
            Fecha::dia($registro->ruta?->fecha_programada),
            $registro->orden_parada,
            $registro->punto?->nombre,
            $registro->punto?->sectorResuelto(),
            $registro->estado_parada,
            $registro->estado_llenado_inicial,
            $registro->porcentaje_llenado_al_vaciar,
            Fecha::hora($registro->hora_estimada_llegada),
            Fecha::hora($registro->hora_real_recoleccion),
            $registro->observaciones,
        ];
    }
}
