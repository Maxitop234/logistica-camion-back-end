<?php

namespace App\Http\Resources;

use App\Models\Punto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Punto
 */
class PuntoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->nombre,
            'nombre_automatico' => (bool) $this->nombre_automatico,
            'direccion' => $this->direccion,
            'tipo_punto' => $this->tipo_punto === Punto::TIPO_CONDOMINIO
                ? Punto::TIPO_CONDOMINIO
                : Punto::TIPO_CALLE,
            'tipo_material' => $this->tipo_material,
            'sector_id' => $this->sector_id,
            'sector' => $this->sector?->nombre,
            'sector_resuelto' => $this->resource->sectorResuelto(),
            'latitud' => (float) $this->latitud,
            'longitud' => (float) $this->longitud,
            'fuente_ubicacion' => $this->fuente_ubicacion ?: Punto::FUENTE_MANUAL,
            'requiere_revision' => (bool) $this->requiere_revision,
            'nota' => $this->nota,
            'codigo_externo' => $this->codigo_externo,
            'porcentaje_llenado' => $this->porcentaje_llenado,
            'estado_llenado' => $this->estado_llenado,
            'origen_actualizacion' => $this->origen_actualizacion ?: Punto::ORIGEN_MANUAL,
            'ultima_actualizacion_estado' => $this->ultima_actualizacion_estado?->toIso8601String(),
            'estado_vigente' => $this->resource->estadoVigente(),
            'estado_vigente_hasta' => $this->estado_vigente_hasta?->toIso8601String(),
            'altura_contenedor_cm' => (float) ($this->altura_contenedor_cm ?: 120.0),
            'tiene_sensor' => $this->resource->tieneSensorVinculado(),
            'sensor_codigo' => $this->sensor_codigo,
            'bateria_voltaje' => $this->bateria_voltaje !== null ? (float) $this->bateria_voltaje : null,
            'ultimo_heartbeat_iot' => $this->ultimo_heartbeat_iot?->toIso8601String(),
            'activo' => (bool) $this->activo,
            'en_ruta' => $this->whenLoaded('paradaActiva', function (): ?array {
                $ruta = $this->paradaActiva?->ruta;

                return $ruta === null ? null : [
                    'ruta_id' => $ruta->id,
                    'estado' => $ruta->estado,
                    'fecha_programada' => $ruta->fecha_programada->toDateString(),
                    'chofer_id' => $ruta->chofer_id,
                    'chofer' => $ruta->chofer->nombre_cifrado,
                    'camion_id' => $ruta->camion_id,
                    'patente' => $ruta->camion->patente,
                ];
            }),
            'lecturas' => $this->whenLoaded(
                'lecturas',
                fn () => LecturaPuntoResource::collection($this->lecturas)->resolve(),
            ),
        ];
    }
}
