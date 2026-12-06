<?php

namespace App\Http\Requests\Reportes;

use App\Services\Exportaciones\Conjuntos\ConjuntoTabular;
use App\Services\Exportaciones\Conjuntos\Filtro;
use Illuminate\Validation\Rule;

/**
 * Reglas de filtros y orden de una tabla de reportes, compartidas por la
 * vista paginada y por la exportación de lo que se ve.
 */
trait ReglasDeTablaDeReporte
{
    /**
     * @param  ConjuntoTabular<*>  $tabla
     * @return array<string, array<int, mixed>>
     */
    protected function reglasDeFiltrosYOrden(ConjuntoTabular $tabla): array
    {
        $claves = array_map(static fn (Filtro $f): string => $f->clave, $tabla->filtros());

        $reglas = [
            'orden' => ['sometimes', 'nullable', 'string', Rule::in(array_keys($tabla->ordenables()))],
            'direccion' => ['sometimes', Rule::in(['asc', 'desc'])],
            'filtros' => ['sometimes', 'array:'.implode(',', $claves)],
        ];
        foreach ($tabla->filtros() as $filtro) {
            $reglas["filtros.{$filtro->clave}"] = ['nullable', ...$filtro->reglas];
        }

        return $reglas;
    }
}
