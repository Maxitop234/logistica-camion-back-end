<?php

namespace App\Http\Requests\Ruta;

use App\Services\OsmRouteOptimizerService;
use App\Services\Rutas\SelectorDePuntos;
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
            'rutas.*.punto_ids.max' => 'Una ruta admite como máximo '.OsmRouteOptimizerService::MAX_PARADAS_POR_RUTA.' paradas.',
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
            'rutas.*.punto_ids' => ['required_without:rutas.*.seleccion', 'array', 'min:1', 'max:'.OsmRouteOptimizerService::MAX_PARADAS_POR_RUTA],
            'rutas.*.punto_ids.*' => ['integer', 'exists:puntos,id'],
            // Sin puntos: se eligen con este criterio cuando se conozca el GPS del chofer.
            'rutas.*.seleccion' => ['sometimes', 'array'],
            'rutas.*.seleccion.criterio' => ['required_with:rutas.*.seleccion', 'in:'.implode(',', SelectorDePuntos::CRITERIOS)],
            'rutas.*.seleccion.cantidad' => ['required_with:rutas.*.seleccion', 'integer', 'between:1,'.OsmRouteOptimizerService::MAX_PARADAS_POR_RUTA],
            'rutas.*.seleccion.priorizar_lleno' => ['required_with:rutas.*.seleccion', 'boolean'],
            ...ReglasDeExtremos::reglas('rutas.*.'),
        ];
    }
}
