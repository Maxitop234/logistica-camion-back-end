<?php

namespace App\Http\Requests\Exportaciones;

use App\Http\Requests\Reportes\ReglasDeTablaDeReporte;
use App\Services\Exportaciones\CatalogoDeConjuntos;
use App\Services\Exportaciones\Conjuntos\ConjuntoTabular;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Exportación de varios conjuntos completos (`conjuntos`) o de una tabla de
 * la sección Reportes tal como se ve (`tabla`, con filtros y orden).
 */
class ExportarRequest extends FormRequest
{
    use ReglasDeTablaDeReporte;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * `conjuntos` y `kpis` llegan separados por comas.
     */
    protected function prepareForValidation(): void
    {
        foreach (['conjuntos', 'kpis'] as $campo) {
            if (is_string($this->query($campo))) {
                $this->merge([$campo => array_values(array_unique(array_filter(explode(',', $this->query($campo)))))]);
            }
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tabla = $this->tabla();
        $periodo = $tabla === null || $tabla->usaPeriodo() ? 'required' : 'nullable';

        return [
            'tabla' => ['sometimes', 'string', Rule::in(array_keys(CatalogoDeConjuntos::TABLAS))],
            'conjuntos' => ['required_without:tabla', 'prohibits:tabla', 'array', 'min:1'],
            'conjuntos.*' => [Rule::in(array_keys(CatalogoDeConjuntos::CONJUNTOS))],
            'formato' => ['required', Rule::in(['pdf', 'xlsx', 'csv'])],
            'fecha_inicio' => [$periodo, 'date_format:Y-m-d'],
            'fecha_fin' => [$periodo, 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'kpis' => ['sometimes', 'array'],
            'kpis.*' => ['string', 'regex:/^KPI-\d{2}$/'],
            ...($tabla === null
                ? ['filtros' => ['prohibited'], 'orden' => ['prohibited'], 'direccion' => ['prohibited']]
                : $this->reglasDeFiltrosYOrden($tabla)),
        ];
    }

    /**
     * Tabla pedida, o `null` si se exportan conjuntos (o si la clave no existe,
     * que la regla de `tabla` rechaza).
     *
     * @return ConjuntoTabular<*>|null
     */
    public function tabla(): ?ConjuntoTabular
    {
        $clave = $this->query('tabla');

        return is_string($clave) && array_key_exists($clave, CatalogoDeConjuntos::TABLAS)
            ? app(CatalogoDeConjuntos::class)->tablaDeReporte($clave)
            : null;
    }
}
