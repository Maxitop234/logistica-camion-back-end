<?php

namespace App\Http\Requests\Importaciones;

use Illuminate\Foundation\Http\FormRequest;

class UbicarPuntoRequest extends FormRequest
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
            'latitud' => ['required', 'numeric', 'between:'.config('ecoruta.zona.latitud_min').','.config('ecoruta.zona.latitud_max')],
            'longitud' => ['required', 'numeric', 'between:'.config('ecoruta.zona.longitud_min').','.config('ecoruta.zona.longitud_max')],
        ];
    }
}
