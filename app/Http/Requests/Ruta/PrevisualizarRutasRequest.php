<?php

namespace App\Http\Requests\Ruta;

use Illuminate\Foundation\Http\FormRequest;

class PrevisualizarRutasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'fecha_programada' => ['required', 'date_format:Y-m-d'],
            'max_puntos' => ['required', 'integer', 'between:1,200'],
            'asignaciones' => ['required', 'array', 'min:1', 'max:20'],
            'asignaciones.*.chofer_id' => ['required', 'integer', 'distinct', 'exists:choferes,id'],
            'asignaciones.*.camion_id' => ['required', 'integer', 'distinct', 'exists:camiones,id'],
        ];
    }
}
