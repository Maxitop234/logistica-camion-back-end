<?php

namespace App\Http\Requests\Punto;

use App\Models\Punto;
use App\Services\Puntos\AccionMasivaDePuntos;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AccionMasivaPuntosRequest extends FormRequest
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
            'accion' => ['required', 'string', Rule::in(AccionMasivaDePuntos::ACCIONES)],
            'punto_ids' => ['required', 'array', 'min:1', 'max:2000'],
            'punto_ids.*' => ['integer', 'distinct', Rule::exists('puntos', 'id')],
            'sector_id' => ['required_if:accion,cambiar_sector', 'integer', Rule::exists('sectores', 'id')->where('activo', true)],
            'tipo_punto' => ['required_if:accion,cambiar_tipo', 'string', Rule::in(Punto::TIPOS_VALIDOS)],
            'desactivar_con_historial' => ['sometimes', 'boolean'],
            'simular' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'punto_ids.*.exists' => 'Uno de los puntos seleccionados ya no existe. Actualiza la lista.',
            'sector_id.required_if' => 'Elige el sector de destino.',
            'sector_id.exists' => 'El sector indicado no existe o está inactivo.',
            'tipo_punto.required_if' => 'Elige el tipo de punto.',
        ];
    }
}
