<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un punto nunca puede estar en dos rutas planificadas o en curso de la misma
 * fecha. `fecha_activa` copia la fecha de la ruta mientras esta sigue activa
 * (la mantienen triggers, sin importar qué código escriba) y un índice único
 * sobre (`punto_id`, `fecha_activa`) lo garantiza incluso con solicitudes
 * simultáneas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ruta_puntos', function (Blueprint $table) {
            $table->date('fecha_activa')->nullable();
        });

        // Si ya hubiera duplicados, la parada de la ruta más antigua conserva la marca.
        DB::unprepared(<<<'SQL'
            UPDATE ruta_puntos rp SET fecha_activa = r.fecha_programada
            FROM rutas r
            WHERE r.id = rp.ruta_id AND r.estado IN ('planificada', 'en_curso')
              AND rp.id = (
                  SELECT min(otra.id) FROM ruta_puntos otra
                  JOIN rutas ro ON ro.id = otra.ruta_id
                  WHERE otra.punto_id = rp.punto_id AND ro.estado IN ('planificada', 'en_curso')
                    AND ro.fecha_programada = r.fecha_programada
              );

            CREATE UNIQUE INDEX ruta_puntos_punto_fecha_activa_unico
                ON ruta_puntos (punto_id, fecha_activa) WHERE fecha_activa IS NOT NULL;

            CREATE OR REPLACE FUNCTION ruta_puntos_fecha_activa() RETURNS trigger AS $$
            BEGIN
                SELECT CASE WHEN estado IN ('planificada', 'en_curso') THEN fecha_programada END
                INTO NEW.fecha_activa FROM rutas WHERE id = NEW.ruta_id;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;

            CREATE TRIGGER ruta_puntos_fecha_activa_trg
                BEFORE INSERT OR UPDATE OF ruta_id, punto_id ON ruta_puntos
                FOR EACH ROW EXECUTE FUNCTION ruta_puntos_fecha_activa();

            CREATE OR REPLACE FUNCTION rutas_fecha_activa() RETURNS trigger AS $$
            BEGIN
                UPDATE ruta_puntos SET fecha_activa =
                    CASE WHEN NEW.estado IN ('planificada', 'en_curso') THEN NEW.fecha_programada END
                WHERE ruta_id = NEW.id;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;

            CREATE TRIGGER rutas_fecha_activa_trg
                AFTER UPDATE OF estado, fecha_programada ON rutas
                FOR EACH ROW
                WHEN (OLD.estado IS DISTINCT FROM NEW.estado OR OLD.fecha_programada IS DISTINCT FROM NEW.fecha_programada)
                EXECUTE FUNCTION rutas_fecha_activa();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS rutas_fecha_activa_trg ON rutas;
            DROP FUNCTION IF EXISTS rutas_fecha_activa();
            DROP TRIGGER IF EXISTS ruta_puntos_fecha_activa_trg ON ruta_puntos;
            DROP FUNCTION IF EXISTS ruta_puntos_fecha_activa();
            DROP INDEX IF EXISTS ruta_puntos_punto_fecha_activa_unico;
        SQL);

        Schema::table('ruta_puntos', function (Blueprint $table) {
            $table->dropColumn('fecha_activa');
        });
    }
};
