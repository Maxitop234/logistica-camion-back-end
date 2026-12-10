<?php

use App\Models\Administrador;
use App\Models\AuditLog;
use App\Models\Chofer;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->adminUser = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $this->adminUser->id]);
});

test('registrar rechaza datos personales en los detalles', function (string $accion, array $detalles) {
    expect(fn () => AuditLog::registrar($accion, null, Request::create('/'), $detalles))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'correo' => ['chofer_email_cambiado', ['email_anterior' => 'a@b.cl']],
    'motivo libre' => ['chofer_desactivado', ['motivo' => 'Licencia médica']],
    'respuesta' => ['licencia_borrado_rechazado', ['respuesta_admin' => 'texto']],
    'archivo' => ['licencia_subida', ['archivo_nombre' => 'licencia_juana.pdf']],
]);

test('depurar convierte correos en huella y textos libres en indicadores', function () {
    $depurados = AuditLog::depurarDetalles('chofer_desactivado', [
        'chofer_id' => 3,
        'email' => ' Juana@Ecoruta.CL ',
        'motivo' => 'Licencia médica',
        'archivo_nombre' => 'x.pdf',
    ]);

    expect($depurados)->toBe([
        'chofer_id' => 3,
        'email_huella' => AuditLog::huella('juana@ecoruta.cl'),
        'con_motivo' => true,
    ]);
});

test('los motivos que son códigos o no son de una persona se conservan', function () {
    expect(AuditLog::depurarDetalles('failed_login', ['motivo' => 'usuario_inactivo']))->toBe(['causa' => 'usuario_inactivo'])
        ->and(AuditLog::depurarDetalles('camion_desactivado', ['motivo' => 'Falla de motor']))->toBe(['motivo' => 'Falla de motor']);
});

test('un login fallido guarda la huella del correo, no el correo', function () {
    $this->postJson('/api/v1/auth/login', ['email' => 'nadie@example.com', 'password' => 'x', 'device_name' => 'pc'])
        ->assertUnauthorized();

    $log = AuditLog::where('accion', 'failed_login')->sole();
    expect($log->detalles['email_huella'])->toBe(AuditLog::huella('nadie@example.com'))
        ->and(json_encode($log->detalles))->not->toContain('nadie@');
});

test('cambiar el correo de un chofer no deja los correos en la auditoría', function () {
    $chofer = Chofer::factory()->create();
    $anterior = $chofer->user->email;

    $this->actingAs($this->adminUser, 'sanctum')
        ->putJson("/api/v1/choferes/{$chofer->id}", ['email' => 'nuevo.correo@ecoruta.test'])
        ->assertOk();

    $log = AuditLog::where('accion', 'chofer_email_cambiado')->sole();
    expect($log->detalles['email_anterior_huella'])->toBe(AuditLog::huella($anterior))
        ->and($log->detalles['email_nuevo_huella'])->toBe(AuditLog::huella('nuevo.correo@ecoruta.test'))
        ->and(json_encode($log->detalles))->not->toContain('@');
});

test('desactivar un chofer no copia el motivo a la auditoría', function () {
    $chofer = Chofer::factory()->create();

    $this->actingAs($this->adminUser, 'sanctum')
        ->deleteJson("/api/v1/choferes/{$chofer->id}", ['motivo' => 'Licencia médica prolongada'])
        ->assertNoContent();

    $log = AuditLog::where('accion', 'chofer_desactivado')->sole();
    expect($log->detalles['con_motivo'])->toBeTrue()
        ->and(json_encode($log->detalles, JSON_UNESCAPED_UNICODE))->not->toContain('médica');
});

test('la migración depura los registros antiguos y deja el trigger activo', function () {
    $insertar = fn (string $accion, array $detalles) => DB::table('audit_logs')->insertGetId([
        'accion' => $accion, 'detalles' => json_encode($detalles), 'created_at' => now(),
    ]);
    $correo = $insertar('chofer_email_cambiado', ['chofer_id' => 1, 'email_anterior' => 'a@b.cl', 'email_nuevo' => 'c@d.cl']);
    $motivo = $insertar('chofer_desactivado', ['chofer_id' => 1, 'motivo' => 'Licencia médica']);
    $limpio = $insertar('ruta_cancelada', ['ruta_id' => 9]);

    (require database_path('migrations/2026_12_10_110000_depurar_datos_personales_de_audit_logs.php'))->up();

    $detalles = fn (int $id): array => json_decode((string) DB::table('audit_logs')->where('id', $id)->value('detalles'), true);
    expect($detalles($correo))->toEqual([
        'chofer_id' => 1,
        'email_anterior_huella' => AuditLog::huella('a@b.cl'),
        'email_nuevo_huella' => AuditLog::huella('c@d.cl'),
    ])
        ->and($detalles($motivo))->toEqual(['chofer_id' => 1, 'con_motivo' => true])
        ->and($detalles($limpio))->toEqual(['ruta_id' => 9])
        ->and(AuditLog::where('accion', 'auditoria_depurada')->sole()->detalles)->toEqual(['filas' => 2, 'motivo_codigo' => 'ley_21719']);

    expect(fn () => DB::table('audit_logs')->where('id', $limpio)->update(['accion' => 'x']))
        ->toThrow(QueryException::class);
});
