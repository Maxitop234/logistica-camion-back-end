<?php

namespace App\Http\Requests\Camion;

use App\Enums\PeriodoDeArriendo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCamionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'patente' => ['required', 'string', 'max:10', 'unique:camiones,patente'],
            'marca' => ['required', 'string', 'max:255'],
            'modelo' => ['required', 'string', 'max:255'],
            'anio' => ['required', 'integer', 'between:1980,'.(now()->year + 1)],
            'capacidad_kg' => ['required', 'numeric', 'gt:0', 'max:999999.99'],
            'rendimiento_km_l' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:50'],
            'arriendo_monto' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'arriendo_periodo' => ['sometimes', Rule::enum(PeriodoDeArriendo::class)],
            'arrendado' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->patente)) {
            $this->merge(['patente' => strtoupper(trim($this->patente))]);
        }
    }
}
