<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Models\Camion;
use App\Models\Chofer;
use App\Models\DesvioRuta;
use App\Services\Exportaciones\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Desvíos de ruta que empezaron en el período.
 *
 * @extends ConjuntoTabular<DesvioRuta>
 */
class Desvios extends ConjuntoTabular
{
    /** @var array<int, Chofer> */
    private array $choferes = [];

    /** @var array<int, Camion> */
    private array $camiones = [];

    public function nombre(): string
    {
        return 'Desvíos';
    }

    public function columnas(): array
    {
        return ['Inicio', 'Fin', 'Ruta', 'Chofer', 'Camión', 'Distancia (m)', 'Separación máxima (m)', 'Motivo', 'Detalle', 'Latitud', 'Longitud', 'Revisado el'];
    }

    public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder
    {
        return DesvioRuta::query()
            ->whereBetween('inicio_en', [$inicio->utc(), $fin->utc()])
            ->orderBy('inicio_en')
            ->orderBy('id');
    }

    /**
     * Carga choferes y camiones de una vez para todos los desvíos.
     */
    public function filas(iterable $registros): array
    {
        $desvios = collect($registros);
        $this->choferes = Chofer::query()->whereIn('id', $desvios->pluck('chofer_id'))->get()->keyBy('id')->all();
        $this->camiones = Camion::query()->whereIn('id', $desvios->pluck('camion_id'))->get()->keyBy('id')->all();

        return parent::filas($registros);
    }

    public function filtros(): array
    {
        return [
            Filtro::chofer(),
            Filtro::camion(),
            Filtro::booleano('revisado', 'Revisado'),
        ];
    }

    public function ordenables(): array
    {
        return ['Inicio' => 'inicio_en', 'Distancia (m)' => 'distancia_m', 'Separación máxima (m)' => 'max_separacion_m'];
    }

    /**
     * @param  Builder<DesvioRuta>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void
    {
        match ($clave) {
            'chofer' => $consulta->where('chofer_id', $valor),
            'camion' => $consulta->where('camion_id', $valor),
            'revisado' => $valor ? $consulta->whereNotNull('revisado_en') : $consulta->whereNull('revisado_en'),
            default => null,
        };
    }

    /**
     * @param  DesvioRuta  $registro
     */
    protected function fila(Model $registro): array
    {
        return [
            Fecha::hora($registro->inicio_en),
            Fecha::hora($registro->fin_en),
            $registro->ruta_id,
            ($this->choferes[$registro->chofer_id] ?? null)?->nombre_cifrado,
            ($this->camiones[$registro->camion_id] ?? null)?->patente,
            $registro->distancia_m,
            $registro->max_separacion_m,
            $registro->motivo_codigo,
            $registro->motivo_texto,
            (float) $registro->centro_latitud,
            (float) $registro->centro_longitud,
            Fecha::hora($registro->revisado_en),
        ];
    }
}
