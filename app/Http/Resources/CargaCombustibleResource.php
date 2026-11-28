<?php

namespace App\Http\Resources;

use App\Models\CargaCombustible;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CargaCombustible
 */
class CargaCombustibleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sync_uuid' => $this->sync_uuid,
            'camion_id' => $this->camion_id,
            'ruta_id' => $this->ruta_id,
            'tipo' => $this->tipo,
            'tipo_etiqueta' => CargaCombustible::TIPOS[$this->tipo] ?? $this->tipo,
            'precio_litro' => $this->precio_litro,
            'monto' => $this->monto,
            'litros' => $this->litros,
            'cargada_en' => $this->cargada_en->toIso8601String(),
            'chofer' => $this->whenLoaded('chofer', fn () => [
                'id' => $this->chofer_id,
                'nombre' => $this->chofer?->nombre_cifrado,
            ]),
        ];
    }
}
