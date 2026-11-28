<?php

namespace App\Http\Requests\Camion;

use Illuminate\Foundation\Http\FormRequest;

class ActualizarCamionesEnMasaRequest extends FormRequest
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
            'camion_ids' => ['required', 'array', 'min:1', 'max:200'],
            'camion_ids.*' => ['integer', 'distinct', 'exists:camiones,id'],
            'capacidad_kg' => ['required_without_all:costo_arriendo_diario,arrendado', 'numeric', 'gt:0', 'max:999999.99'],
            'costo_arriendo_diario' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'arrendado' => ['sometimes', 'boolean'],
        ];
    }
}
