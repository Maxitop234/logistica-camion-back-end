<?php

namespace App\Http\Requests\Ruta;

use App\Support\DiaDeNegocio;
use Illuminate\Foundation\Http\FormRequest;

class GenerarRutaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fecha_programada.after_or_equal' => 'La fecha de la ruta no puede ser pasada.',
            'cantidad.integer' => 'La cantidad de puntos debe ser un número entero.',
            'cantidad.min' => 'La ruta necesita al menos un punto.',
            'punto_ids.required_if_accepted' => 'Elige al menos un punto para la ruta.',
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'camion_id' => ['required', 'integer', 'exists:camiones,id'],
            'chofer_id' => ['required', 'integer', 'exists:choferes,id'],
            'fecha_programada' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.DiaDeNegocio::hoy()->format('Y-m-d')],
            'cantidad' => ['sometimes', 'integer', 'min:1'],
            'criterio' => ['sometimes', 'in:llenos,cercanos'],
            'manual' => ['sometimes', 'boolean'],
            'punto_ids' => ['required_if_accepted:manual', 'array', 'min:1', 'max:500'],
            'punto_ids.*' => ['integer', 'distinct', 'exists:puntos,id'],
            ...ReglasDeExtremos::reglas(),
        ];
    }
}
