<?php

namespace App\Http\Requests\Exportaciones;

use App\Services\Exportaciones\CatalogoDeConjuntos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExportarRequest extends FormRequest
{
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
        return [
            'conjuntos' => ['required', 'array', 'min:1'],
            'conjuntos.*' => [Rule::in(array_keys(CatalogoDeConjuntos::CONJUNTOS))],
            'formato' => ['required', Rule::in(['pdf', 'xlsx', 'csv'])],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'kpis' => ['sometimes', 'array'],
            'kpis.*' => ['string', 'regex:/^KPI-\d{2}$/'],
        ];
    }
}
