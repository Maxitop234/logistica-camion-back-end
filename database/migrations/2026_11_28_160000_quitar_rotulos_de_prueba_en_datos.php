<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Quita de los datos ya sembrados los rótulos que se ven en pantalla
 * (modelo de camión, código de sensor y observaciones de paradas).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE camiones SET modelo = replace(modelo, ' (Demo)', '') WHERE modelo LIKE '% (Demo)'");

        foreach (['dispositivos', 'codigos_vinculacion'] as $tabla) {
            DB::statement("UPDATE {$tabla} SET codigo_hardware = replace(codigo_hardware, 'ESP32-DEMO-', 'ESP32-TCO-') WHERE codigo_hardware LIKE 'ESP32-DEMO-%'");
        }

        DB::statement("UPDATE puntos SET sensor_codigo = replace(sensor_codigo, 'ESP32-DEMO-', 'ESP32-TCO-') WHERE sensor_codigo LIKE 'ESP32-DEMO-%'");

        DB::statement("UPDATE ruta_puntos SET observaciones = replace(observaciones, ' (demo).', '.') WHERE observaciones LIKE '% (demo).'");
    }

    public function down(): void
    {
        // Cambio de texto sin vuelta atrás.
    }
};
