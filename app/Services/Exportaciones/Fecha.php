<?php

namespace App\Services\Exportaciones;

use App\Support\DiaDeNegocio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Fecha (o fecha y hora) de una celda, en la zona de la operación.
 */
final readonly class Fecha
{
    private function __construct(public CarbonImmutable $valor, public bool $conHora) {}

    public static function dia(?CarbonInterface $fecha): ?self
    {
        return $fecha === null ? null : new self(CarbonImmutable::parse($fecha->format('Y-m-d')), false);
    }

    public static function hora(?CarbonInterface $instante): ?self
    {
        return $instante === null
            ? null
            : new self(CarbonImmutable::instance($instante)->setTimezone(DiaDeNegocio::zona()), true);
    }

    public function texto(): string
    {
        return $this->valor->format($this->conHora ? 'd-m-Y H:i' : 'd-m-Y');
    }
}
