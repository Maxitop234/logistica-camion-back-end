<?php

namespace App\Http\Requests\Reportes;

use App\Services\Exportaciones\CatalogoDeConjuntos;
use App\Services\Exportaciones\Conjuntos\ConjuntoTabular;
use App\Services\Reportes\ConsultorDeReportes;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Página de una tabla de reportes: período (si la tabla lo usa), filtros
 * declarados por la tabla (`filtros[clave]=valor`), orden y paginación.
 */
class ConsultarReporteRequest extends FormRequest
{
    use ReglasDeTablaDeReporte;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tabla = $this->tabla();
        $periodo = $tabla->usaPeriodo() ? 'required' : 'nullable';

        return [
            'fecha_inicio' => [$periodo, 'date_format:Y-m-d'],
            'fecha_fin' => [$periodo, 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'pagina' => ['sometimes', 'integer', 'min:1'],
            'por_pagina' => ['sometimes', 'integer', 'between:1,'.ConsultorDeReportes::MAX_POR_PAGINA],
            ...$this->reglasDeFiltrosYOrden($tabla),
        ];
    }

    /**
     * @return ConjuntoTabular<*>
     */
    public function tabla(): ConjuntoTabular
    {
        return app(CatalogoDeConjuntos::class)->tablaDeReporte($this->clave());
    }

    /**
     * @return key-of<CatalogoDeConjuntos::TABLAS>
     */
    public function clave(): string
    {
        $clave = $this->route('tablaReporte');
        abort_unless(is_string($clave) && array_key_exists($clave, CatalogoDeConjuntos::TABLAS), 404);

        return $clave;
    }
}
