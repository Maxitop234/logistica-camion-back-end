<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\Chofer;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Foto actual de los choferes, sin RUT ni teléfono.
 *
 * @extends ConjuntoTabular<Chofer>
 */
class Choferes extends ConjuntoTabular
{
    public function nombre(): string
    {
        return 'Choferes';
    }

    public function columnas(): array
    {
        return ['ID', 'Nombre', 'Correo', 'Clase de licencia', 'Estado de licencia', 'Cuenta activa', 'Disponible', 'Camión asignado', 'Desactivado el', 'Motivo de desactivación', 'Creado el'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return Chofer::query()->with(['user', 'camionActual'])->orderBy('id');
    }

    public function usaPeriodo(): bool
    {
        return false;
    }

    public function filtros(): array
    {
        return [
            Filtro::seleccion('estado_licencia', 'Estado de licencia', [Chofer::LICENCIA_PENDIENTE => 'Pendiente', Chofer::LICENCIA_VERIFICADA => 'Verificada', Chofer::LICENCIA_RECHAZADA => 'Rechazada']),
            Filtro::booleano('cuenta_activa', 'Cuenta activa'),
            Filtro::booleano('disponible', 'Disponible'),
        ];
    }

    public function ordenables(): array
    {
        return ['ID' => 'id', 'Creado el' => 'created_at'];
    }

    /**
     * @param  Builder<Chofer>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'estado_licencia' => $consulta->where('licencia_estado', $valor),
            'cuenta_activa' => $consulta->whereHas('user', fn (Builder $u) => $u->where('is_active', $valor)),
            'disponible' => $consulta->where('disponible', $valor),
            default => null,
        };
    }

    /**
     * @param  Chofer  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            $registro->id,
            $registro->nombre_cifrado,
            $registro->user->email,
            $registro->licencia_clase ?? 'Pendiente',
            $registro->licencia_estado,
            (bool) $registro->user->is_active,
            (bool) $registro->disponible,
            $registro->camionActual?->patente,
            Fecha::hora($registro->desactivado_en),
            $registro->motivo_desactivacion,
            Fecha::hora($registro->created_at),
        ];
    }
}
