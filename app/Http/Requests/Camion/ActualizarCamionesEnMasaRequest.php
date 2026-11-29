<?php

namespace App\Http\Requests\Camion;

use App\Enums\PeriodoDeArriendo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'capacidad_kg' => ['required_without_all:arriendo_monto,arriendo_periodo,arrendado', 'numeric', 'gt:0', 'max:999999.99'],
            // Monto y periodo van juntos: uno sin el otro cambiaría el costo sin querer.
            'arriendo_monto' => ['required_with:arriendo_periodo', 'integer', 'min:0', 'max:100000000'],
            'arriendo_periodo' => ['required_with:arriendo_monto', Rule::enum(PeriodoDeArriendo::class)],
            'arrendado' => ['sometimes', 'boolean'],
        ];
    }
}
