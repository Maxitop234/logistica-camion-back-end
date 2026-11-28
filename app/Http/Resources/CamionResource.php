<?php

namespace App\Http\Resources;

use App\Models\Camion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Camion
 */
class CamionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'patente' => $this->patente,
            'marca' => $this->marca,
            'modelo' => $this->modelo,
            'anio' => $this->anio,
            'capacidad_kg' => $this->capacidad_kg,
            'rendimiento_km_l' => $this->rendimiento_km_l !== null ? (float) $this->rendimiento_km_l : null,
            'costo_arriendo_diario' => $this->costo_arriendo_diario !== null ? (int) $this->costo_arriendo_diario : null,
            'arrendado' => $this->arrendado,
            'estado_operativo' => $this->estado_operativo,
            'motivo_desactivacion' => $this->motivo_desactivacion,
            'desactivado_en' => $this->desactivado_en?->toIso8601String(),
            'chofer_actual' => $this->whenLoaded('choferActual', fn () => $this->choferActual ? [
                'id' => $this->choferActual->id,
                'nombre' => $this->choferActual->nombre_cifrado,
            ] : null),
            'ruta_activa' => $this->whenLoaded('rutaActiva', fn () => $this->rutaActiva ? [
                'id' => $this->rutaActiva->id,
                'estado' => $this->rutaActiva->estado,
                'fecha_programada' => $this->rutaActiva->fecha_programada->toDateString(),
            ] : null),
            'ultima_posicion' => [
                'latitud' => $this->ultima_latitud,
                'longitud' => $this->ultima_longitud,
                'velocidad_kmh' => $this->velocidad_actual_kmh,
                'actualizada_en' => $this->ultima_actualizacion_gps,
            ],
        ];
    }
}
