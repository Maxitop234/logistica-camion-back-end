<?php

namespace App\Http\Requests\Licencia;

use App\Models\Chofer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VerificarLicenciaChoferRequest extends FormRequest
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
            'licencia_clase' => ['required', 'string', Rule::in(Chofer::CLASES_LICENCIA)],
        ];
    }
}
