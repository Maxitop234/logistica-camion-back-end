<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\RutaPunto;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Paradas recolectadas dentro del período, según la hora real de recolección.
 *
 * @extends ConjuntoTabular<RutaPunto>
 */
class Recolecciones extends ConjuntoTabular
{
    /** @var array<string, string> */
    public const ESTADOS_PARADA = [
        RutaPunto::ESTADO_PENDIENTE => 'Pendiente',
        RutaPunto::ESTADO_RECOLECTADO => 'Recolectada',
        RutaPunto::ESTADO_OMITIDO => 'Omitida',
    ];

    public function nombre(): string
    {
        return 'Recolecciones';
    }

    public function columnas(): array
    {
        return ['Fecha y hora', 'Punto', 'Sector', 'Nivel al vaciar (%)', 'Ruta', 'Chofer', 'Camión', 'Enviada sin conexión', 'Observaciones'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return RutaPunto::query()
            ->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO)
            ->whereBetween('hora_real_recoleccion', [$inicio->utc(), $fin->utc()])
            ->with(['punto.sector', 'ruta.chofer', 'ruta.camion'])
            ->orderBy('hora_real_recoleccion')
            ->orderBy('id');
    }

    public function filtros(): array
    {
        return [
            Filtro::sector(),
            Filtro::chofer(),
            Filtro::camion(),
        ];
    }

    public function ordenables(): array
    {
        return ['Fecha y hora' => 'hora_real_recoleccion', 'Nivel al vaciar (%)' => 'porcentaje_llenado_al_vaciar'];
    }

    /**
     * @param  Builder<RutaPunto>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'sector' => $consulta->whereHas('punto', fn (Builder $q) => $q->where('sector_id', $valor)),
            'chofer' => $consulta->whereHas('ruta', fn (Builder $q) => $q->where('chofer_id', $valor)),
            'camion' => $consulta->whereHas('ruta', fn (Builder $q) => $q->where('camion_id', $valor)),
            default => null,
        };
    }

    /**
     * @param  RutaPunto  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            Fecha::hora($registro->hora_real_recoleccion),
            $registro->punto?->nombre,
            $registro->punto?->sectorResuelto(),
            $registro->porcentaje_llenado_al_vaciar,
            $registro->ruta_id,
            $registro->ruta?->chofer->nombre_cifrado,
            $registro->ruta?->camion->patente,
            (bool) $registro->sincronizado_offline,
            $registro->observaciones,
        ];
    }
}
