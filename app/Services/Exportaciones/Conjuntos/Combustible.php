<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\CargaCombustible;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Cargas de combustible registradas en el período.
 *
 * @extends ConjuntoTabular<CargaCombustible>
 */
class Combustible extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Combustible';
    }

    public function columnas(): array
    {
        return ['Fecha y hora', 'Camión', 'Chofer', 'Tipo', 'Precio por litro (CLP)', 'Litros', 'Monto (CLP)', 'Ruta'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return CargaCombustible::query()
            ->whereBetween('cargada_en', [$inicio->utc(), $fin->utc()])
            ->with(['chofer', 'camion'])
            ->orderBy('cargada_en')
            ->orderBy('id');
    }

    public function filtros(): array
    {
        return [
            Filtro::chofer(),
            Filtro::camion(),
            Filtro::seleccion('tipo', 'Tipo', CargaCombustible::TIPOS),
        ];
    }

    public function ordenables(): array
    {
        return ['Fecha y hora' => 'cargada_en', 'Litros' => 'litros', 'Monto (CLP)' => 'monto'];
    }

    /**
     * @param  Builder<CargaCombustible>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'chofer' => $consulta->where('chofer_id', $valor),
            'camion' => $consulta->where('camion_id', $valor),
            'tipo' => $consulta->where('tipo', $valor),
            default => null,
        };
    }

    /**
     * @param  CargaCombustible  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            Fecha::hora($registro->cargada_en),
            $registro->camion->patente,
            $registro->chofer->nombre_cifrado,
            CargaCombustible::TIPOS[$registro->tipo] ?? $registro->tipo,
            $registro->precio_litro,
            $registro->litros,
            $registro->monto,
            $registro->ruta_id,
        ];
    }
}
