<?php

namespace App\Http\Requests\Importaciones;

use Illuminate\Foundation\Http\FormRequest;

class ImportarArchivoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El mapeo llega como JSON dentro del formulario multipart.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('mapeo'))) {
            $this->merge(['mapeo' => json_decode($this->input('mapeo'), true) ?? 'invalido']);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'archivo' => ['required', 'file', 'extensions:csv,xlsx', 'max:5120'],
            'mapeo' => ['sometimes', 'array', 'max:30'],
            'mapeo.*' => ['integer', 'between:-1,200'],
            'sector' => ['sometimes', 'nullable', 'string', 'max:150'],
            'geocodificar' => ['sometimes', 'boolean'],
        ];
    }
}
