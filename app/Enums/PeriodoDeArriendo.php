<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

/**
 * Periodo en que se pacta el arriendo de un camión.
 */
enum PeriodoDeArriendo: string
{
    case Dia = 'dia';
    case Semana = 'semana';
    case Mes = 'mes';

    /**
     * Costo que corresponde a la fecha `Y-m-d`. El mensual se reparte en los
     * días reales de ese mes calendario.
     */
    public function costoDiario(int $monto, string $dia): float
    {
        return match ($this) {
            self::Dia => (float) $monto,
            self::Semana => $monto / 7,
            self::Mes => $monto / CarbonImmutable::parse($dia)->daysInMonth,
        };
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::Dia => 'Día',
            self::Semana => 'Semana',
            self::Mes => 'Mes',
        };
    }
}
