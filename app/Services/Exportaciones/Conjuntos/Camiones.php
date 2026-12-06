<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Enums\PeriodoDeArriendo;
use App\Models\Camion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Foto actual de la flota.
 *
 * @extends ConjuntoTabular<Camion>
 */
class Camiones extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Camiones';
    }

    public function columnas(): array
    {
        return ['ID', 'Patente', 'Marca', 'Modelo', 'Año', 'Capacidad (kg)', 'Arrendado', 'Monto del arriendo (CLP)', 'Periodo del arriendo', 'Rendimiento (km/L)', 'Estado', 'Chofer asignado'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return Camion::query()->with('choferActual')->orderBy('patente');
    }

    public function usaPeriodo(): bool
    {
        return false;
    }

    public function filtros(): array
    {
        return [
            Filtro::seleccion('estado', 'Estado', ['disponible' => 'Disponible', 'en_ruta' => 'En ruta', 'mantenimiento' => 'Mantenimiento', 'inactivo' => 'Inactivo']),
            Filtro::booleano('arrendado', 'Arrendado'),
        ];
    }

    public function ordenables(): array
    {
        return ['ID' => 'id', 'Patente' => 'patente', 'Marca' => 'marca', 'Año' => 'anio', 'Capacidad (kg)' => 'capacidad_kg'];
    }

    /**
     * @param  Builder<Camion>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'estado' => $consulta->where('estado_operativo', $valor),
            'arrendado' => $consulta->where('arrendado', $valor),
            default => null,
        };
    }

    /**
     * @param  Camion  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            $registro->id,
            $registro->patente,
            $registro->marca,
            $registro->modelo,
            $registro->anio,
            (float) $registro->capacidad_kg,
            (bool) $registro->arrendado,
            $registro->arriendo_monto,
            $registro->arriendo_monto === null ? null : PeriodoDeArriendo::from($registro->arriendo_periodo)->etiqueta(),
            $registro->rendimiento_km_l !== null ? (float) $registro->rendimiento_km_l : null,
            $registro->estado_operativo,
            $registro->choferActual?->nombre_cifrado,
        ];
    }
}
