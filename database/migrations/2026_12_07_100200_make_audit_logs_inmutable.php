<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * La auditoría no se edita ni se borra, ni siquiera con acceso a la base:
     * un trigger rechaza UPDATE y DELETE. Única excepción: la acción
     * `ON DELETE SET NULL` de la llave a `users`, que solo pone `user_id` en
     * NULL cuando se elimina la cuenta. El vaciado total (TRUNCATE, usado por
     * `ecoruta:preparar-produccion`) no dispara triggers de fila.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_logs_inmutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'UPDATE'
                   AND OLD.user_id IS NOT NULL
                   AND NEW.user_id IS NULL
                   AND (to_jsonb(NEW) - 'user_id') = (to_jsonb(OLD) - 'user_id') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'audit_logs es inmutable: no se permite % de registros', TG_OP
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER audit_logs_inmutable
            BEFORE UPDATE OR DELETE ON audit_logs
            FOR EACH ROW EXECUTE FUNCTION audit_logs_inmutable()
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_inmutable ON audit_logs');
        DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_inmutable()');
    }
};
