<?php

namespace App\Http\Requests\Ruta;

use Illuminate\Foundation\Http\FormRequest;

class CrearRutasMultiplesRequest extends FormRequest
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
            'rutas' => ['required', 'array', 'min:1', 'max:20'],
            'rutas.*.chofer_id' => ['required', 'integer', 'distinct', 'exists:choferes,id'],
            'rutas.*.camion_id' => ['required', 'integer', 'distinct', 'exists:camiones,id'],
            'rutas.*.punto_ids' => ['required', 'array', 'min:1', 'max:200'],
            'rutas.*.punto_ids.*' => ['integer', 'exists:puntos,id'],
        ];
    }
}
