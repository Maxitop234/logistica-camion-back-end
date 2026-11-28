<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Origen y destino usados por cada ruta, y estado `pendiente_ubicacion` (a la
 * espera del GPS del chofer), que también reserva sus puntos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rutas', function (Blueprint $table) {
            foreach (['origen', 'destino'] as $extremo) {
                $table->string("{$extremo}_tipo", 10)->nullable();
                $table->decimal("{$extremo}_latitud", 10, 7)->nullable();
                $table->decimal("{$extremo}_longitud", 10, 7)->nullable();
                $table->string("{$extremo}_nombre", 160)->nullable();
            }
            // Momento en que el GPS del chofer generó una ruta pendiente.
            $table->timestampTz('activada_en')->nullable();
        });

        $this->reservarEn("'planificada', 'en_curso', 'pendiente_ubicacion'");
    }

    public function down(): void
    {
        DB::table('rutas')->where('estado', 'pendiente_ubicacion')->update(['estado' => 'cancelada']);
        $this->reservarEn("'planificada', 'en_curso'");

        Schema::table('rutas', function (Blueprint $table) {
            $table->dropColumn([
                'origen_tipo', 'origen_latitud', 'origen_longitud', 'origen_nombre',
                'destino_tipo', 'destino_latitud', 'destino_longitud', 'destino_nombre',
                'activada_en',
            ]);
        });
    }

    /**
     * Redefine los triggers que mantienen `ruta_puntos.fecha_activa`.
     *
     * @param  literal-string  $estados
     */
    private function reservarEn(string $estados): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION ruta_puntos_fecha_activa() RETURNS trigger AS \$\$
            BEGIN
                SELECT CASE WHEN estado IN ({$estados}) THEN fecha_programada END
                INTO NEW.fecha_activa FROM rutas WHERE id = NEW.ruta_id;
                RETURN NEW;
            END \$\$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION rutas_fecha_activa() RETURNS trigger AS \$\$
            BEGIN
                UPDATE ruta_puntos SET fecha_activa =
                    CASE WHEN NEW.estado IN ({$estados}) THEN NEW.fecha_programada END
                WHERE ruta_id = NEW.id;
                RETURN NEW;
            END \$\$ LANGUAGE plpgsql;
        SQL);
    }
};
