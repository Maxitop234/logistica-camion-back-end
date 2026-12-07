<?php

namespace App\Console\Commands;

use App\Services\LimpiezaDeTelemetria;
use Illuminate\Console\Command;

class LimpiarTelemetriaGpsCommand extends Command
{
    protected $signature = 'ecoruta:limpiar-gps {--dias= : Días a conservar (por defecto GPS_RETENCION_DIAS)}';

    protected $description = 'Borra la traza GPS más antigua que la retención configurada (GPS_RETENCION_DIAS).';

    public function handle(LimpiezaDeTelemetria $limpieza): int
    {
        $dias = $this->option('dias');
        $borradas = $limpieza->ejecutar($dias === null ? null : (int) $dias);
        $this->info("{$borradas} posiciones GPS eliminadas.");

        return self::SUCCESS;
    }
}
