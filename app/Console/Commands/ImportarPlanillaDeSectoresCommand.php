<?php

namespace App\Console\Commands;

use App\Concerns\InformaResultadoDeImportacion;
use App\Services\Puntos\ArchivoDeImportacionInvalido;
use App\Services\Puntos\ImportadorDePlanillaDeSectores;
use Illuminate\Console\Command;

class ImportarPlanillaDeSectoresCommand extends Command
{
    use InformaResultadoDeImportacion;

    protected $signature = 'sectores:importar-planilla
        {archivo : Ruta del .xlsx de georreferenciación (no lo guardes en el repositorio)}
        {--con-dias : Toma los días marcados en la planilla para los sectores sin días}
        {--dry-run : Muestra el resultado sin guardar cambios}';

    protected $description = 'Importa los sectores, su periodicidad semanal y los puntos esperados desde la planilla Excel de la empresa.';

    public function handle(ImportadorDePlanillaDeSectores $importador): int
    {
        try {
            $reporte = $importador->importar(
                $this->rutaDelArchivo(),
                (bool) $this->option('con-dias'),
                (bool) $this->option('dry-run'),
            );
        } catch (ArchivoDeImportacionInvalido $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->table(['Sector', 'Días', 'Veces por semana', 'Puntos esperados', 'Resultado', 'Lista de Google Maps'], $reporte->filas);
        $this->info(sprintf(
            'Sectores en la planilla: %d (%d creados, %d actualizados, %d sin cambios). Puntos esperados: %d.',
            count($reporte->filas),
            $reporte->creados,
            $reporte->actualizados,
            $reporte->sinCambios,
            array_sum(array_column($reporte->filas, 'puntos_esperados')),
        ));

        return self::SUCCESS;
    }
}
