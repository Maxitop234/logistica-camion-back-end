<?php

namespace App\Console\Commands;

use App\Services\Produccion\PreparadorDeProduccion;
use Illuminate\Console\Command;
use Throwable;

use function Laravel\Prompts\confirm;

class PrepararProduccionCommand extends Command
{
    protected $signature = 'ecoruta:preparar-produccion
        {--dry-run : Solo muestra los conteos y lo que haría}
        {--password= : Contraseña de las tres cuentas (o variable ECORUTA_PASSWORD)}
        {--force : No pide confirmación}';

    protected $description = 'Deja la base lista para el ambiente real: tres cuentas internas, puntos reales sin medición y sin datos de demostración.';

    public function handle(PreparadorDeProduccion $preparador): int
    {
        if (config('app.demo_mode')) {
            $this->error('Con APP_DEMO_MODE=true no se prepara producción. Pon APP_DEMO_MODE=false en el entorno y reintenta.');

            return self::FAILURE;
        }

        $antes = $preparador->conteos();
        $this->mostrar('Filas por tabla (antes)', $antes);

        $noReales = $preparador->puntosNoReales();
        $this->line('Puntos que no vienen de la georreferenciación real y se borrarán: '.($noReales === [] ? 'ninguno' : count($noReales)));
        foreach ($noReales as $linea) {
            $this->line("  - {$linea}");
        }
        $this->line('Cuentas: '.implode(', ', [PreparadorDeProduccion::CORREO_ADMIN, ...PreparadorDeProduccion::CORREOS_CHOFERES]));

        if ($this->option('dry-run')) {
            $this->info('Modo de prueba: no se cambió nada.');

            return self::SUCCESS;
        }

        $opcion = $this->option('password');
        $entorno = getenv('ECORUTA_PASSWORD');
        $password = is_string($opcion) && $opcion !== '' ? $opcion : (is_string($entorno) ? $entorno : '');
        if ($password === '') {
            $this->error('Falta la contraseña de las cuentas: usa --password o la variable ECORUTA_PASSWORD.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! confirm('Se borrará TODO el historial y los datos de demostración de esta base. ¿Continuar?', default: false)) {
            $this->warn('Cancelado.');

            return self::FAILURE;
        }

        try {
            $preparador->ejecutar($password);
        } catch (Throwable $e) {
            $this->error('No se hizo ningún cambio: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->mostrar('Filas por tabla (después)', $preparador->conteos());
        $this->info('Listo. Las tres cuentas quedaron con la contraseña indicada y sin cambio obligatorio.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $conteos
     */
    private function mostrar(string $titulo, array $conteos): void
    {
        $this->line($titulo);
        $this->table(['Tabla', 'Filas'], array_map(fn (string $t, int $n): array => [$t, $n], array_keys($conteos), $conteos));
    }
}
