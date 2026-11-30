<?php

namespace App\Http\Requests\Ruta;

use App\Support\DiaDeNegocio;
use Illuminate\Foundation\Http\FormRequest;

class CrearRutasMultiplesRequest extends FormRequest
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
            'rutas.*.cantidad.integer' => 'La cantidad de puntos debe ser un número entero.',
            'rutas.*.cantidad.min' => 'Cada ruta necesita al menos un punto.',
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'fecha_programada' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.DiaDeNegocio::hoy()->format('Y-m-d')],
            'rutas' => ['required', 'array', 'min:1', 'max:20'],
            'rutas.*.chofer_id' => ['required', 'integer', 'distinct', 'exists:choferes,id'],
            'rutas.*.camion_id' => ['required', 'integer', 'distinct', 'exists:camiones,id'],
            'rutas.*.cantidad' => ['sometimes', 'integer', 'min:1'],
            'rutas.*.criterio' => ['sometimes', 'in:llenos,cercanos'],
            'rutas.*.manual' => ['sometimes', 'boolean'],
            'rutas.*.punto_ids' => ['required_without:rutas.*.cantidad', 'required_if_accepted:rutas.*.manual', 'array', 'min:1', 'max:500'],
            'rutas.*.punto_ids.*' => ['integer', 'exists:puntos,id'],
            ...ReglasDeExtremos::reglas('rutas.*.'),
        ];
    }
}
