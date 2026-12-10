<?php

namespace App\Http\Requests\Chofer;

use App\Services\Privacidad\AnonimizadorDeChofer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AnonimizarChoferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El motivo es un código (no texto libre) para no guardar datos personales en la auditoría.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'motivo' => ['required', 'string', Rule::in(AnonimizadorDeChofer::MOTIVOS)],
            'confirmacion' => ['required', 'string', 'in:ANONIMIZAR'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirmacion.in' => 'Escribe ANONIMIZAR para confirmar: la acción no se puede deshacer.',
        ];
    }
}
