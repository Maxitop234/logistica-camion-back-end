<?php

use App\Models\AuditLog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Depuración única de `audit_logs` (Ley 21.719): los registros anteriores
 * guardaban correos y textos libres en `detalles`. Se aplican las mismas
 * reglas que `AuditLog::depurarDetalles` usa desde ahora: correo a huella,
 * texto libre a `con_<campo>`, nombres de archivo fuera.
 *
 * Es la única excepción a la inmutabilidad: el trigger se desactiva solo
 * dentro de esta transacción y la depuración queda registrada como
 * `auditoria_depurada` con la cantidad de filas tocadas. Irreversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        $esPostgres = DB::connection()->getDriverName() === 'pgsql';

        DB::transaction(function () use ($esPostgres): void {
            if ($esPostgres) {
                DB::statement('ALTER TABLE audit_logs DISABLE TRIGGER audit_logs_inmutable');
            }

            $filas = 0;
            DB::table('audit_logs')->whereNotNull('detalles')->orderBy('id')
                ->each(function (object $fila) use (&$filas): void {
                    $detalles = json_decode((string) $fila->detalles, true);
                    if (! is_array($detalles)) {
                        return;
                    }

                    $depurados = AuditLog::depurarDetalles((string) $fila->accion, $detalles);
                    if ($depurados === $detalles) {
                        return;
                    }

                    DB::table('audit_logs')->where('id', $fila->id)->update([
                        'detalles' => json_encode($depurados, JSON_UNESCAPED_UNICODE),
                    ]);
                    $filas++;
                });

            if ($esPostgres) {
                DB::statement('ALTER TABLE audit_logs ENABLE TRIGGER audit_logs_inmutable');
            }

            if ($filas > 0) {
                DB::table('audit_logs')->insert([
                    'accion' => 'auditoria_depurada',
                    'detalles' => json_encode(['filas' => $filas, 'motivo_codigo' => 'ley_21719']),
                    'created_at' => now(),
                ]);
            }
        });
    }

    /**
     * Los datos quitados no se pueden recuperar.
     */
    public function down(): void {}
};
