<?php

namespace App\Http\Requests\Combustible;

use App\Models\CargaCombustible;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCargaCombustibleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El camión no se acepta del cliente: lo determina el servidor.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'sync_uuid' => ['required', 'uuid'],
            'tipo' => ['required', 'string', Rule::in(array_keys(CargaCombustible::TIPOS))],
            'precio_litro' => ['required', 'numeric', 'between:100,10000'],
            'monto' => ['required', 'integer', 'between:500,5000000'],
            'cargada_en' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(10)->toIso8601String()],
        ];
    }
}
