<?php

namespace App\Services\Rutas;

use App\Services\OsmRouteOptimizerService;

/**
 * Origen o destino de una ruta.
 */
final readonly class Extremo
{
    public const GPS = 'gps';

    public const MANUAL = 'manual';

    public const PLANTA = 'planta';

    public const NOMBRE_GPS = 'Ubicación del chofer';

    private function __construct(
        public string $tipo,
        public float $latitud,
        public float $longitud,
        public string $nombre,
    ) {}

    public static function gps(float $latitud, float $longitud): self
    {
        return new self(self::GPS, $latitud, $longitud, self::NOMBRE_GPS);
    }

    public static function manual(float $latitud, float $longitud): self
    {
        return new self(self::MANUAL, $latitud, $longitud, 'Punto elegido en el mapa');
    }

    public static function planta(): self
    {
        return new self(self::PLANTA, OsmRouteOptimizerService::PLANTA_LAT, OsmRouteOptimizerService::PLANTA_LNG, 'Planta Terranova');
    }

    /**
     * Destino pedido: un punto del mapa o, por defecto, la planta.
     *
     * @param  array<string, mixed>|null  $pedido
     */
    public static function destino(?array $pedido): self
    {
        return isset($pedido['latitud'], $pedido['longitud']) && ($pedido['tipo'] ?? self::MANUAL) !== self::PLANTA
            ? self::manual((float) $pedido['latitud'], (float) $pedido['longitud'])
            : self::planta();
    }

    /**
     * Columnas de `rutas` para este extremo.
     *
     * @param  'origen'|'destino'  $extremo
     * @return array<string, float|string>
     */
    public function columnas(string $extremo): array
    {
        return [
            "{$extremo}_tipo" => $this->tipo,
            "{$extremo}_latitud" => $this->latitud,
            "{$extremo}_longitud" => $this->longitud,
            "{$extremo}_nombre" => $this->nombre,
        ];
    }
}
