<?php

use App\Models\Administrador;
use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\LicenciaArchivo;
use App\Models\NotificacionChofer;
use App\Models\Ruta;
use App\Models\TelemetriaGps;
use App\Models\User;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->adminUser = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $this->adminUser->id]);
    $this->chofer = Chofer::factory()->create([
        'nombre_cifrado' => 'Juana Pérez',
        'telefono_cifrado' => '+56911112222',
    ]);
    $this->camion = Camion::factory()->create(['estado_operativo' => 'disponible', 'chofer_actual_id' => $this->chofer->id]);
    $this->ruta = Ruta::create([
        'camion_id' => $this->camion->id, 'chofer_id' => $this->chofer->id,
        'fecha_programada' => now()->toDateString(), 'estado' => Ruta::ESTADO_COMPLETADA,
        'total_puntos_evaluados' => 0, 'puntos_incluidos_count' => 0, 'puntos_excluidos_count' => 0,
    ]);
    TelemetriaGps::create([
        'ruta_id' => $this->ruta->id, 'camion_id' => $this->camion->id, 'chofer_id' => $this->chofer->id,
        'ping_uuid' => (string) Str::uuid(), 'latitud' => -38.7, 'longitud' => -72.6,
        'velocidad_kmh' => 20, 'precision_m' => 5, 'es_simulado' => false, 'capturado_en' => now()->subHour(),
    ]);
});

// --- Auditoría de consultas -------------------------------------------------

test('consultar la ficha de un chofer queda auditado sin datos personales', function () {
    $this->actingAs($this->adminUser, 'sanctum')->getJson("/api/v1/choferes/{$this->chofer->id}")->assertOk();

    $log = AuditLog::where('accion', 'chofer_consultado')->sole();
    expect($log->user_id)->toBe($this->adminUser->id)
        ->and($log->detalles)->toBe(['chofer' => $this->chofer->id])
        ->and(json_encode($log->detalles))->not->toContain('Juana');
});

test('las consultas repetidas dentro de la ventana se registran una vez', function () {
    $admin = $this->actingAs($this->adminUser, 'sanctum');
    $admin->getJson('/api/v1/gps/flota')->assertOk();
    $admin->getJson('/api/v1/gps/flota')->assertOk();
    $admin->getJson("/api/v1/rutas/{$this->ruta->id}/traza")->assertOk();
    $admin->getJson('/api/v1/choferes')->assertOk();

    expect(AuditLog::where('accion', 'flota_gps_consultada')->count())->toBe(1)
        ->and(AuditLog::where('accion', 'traza_gps_consultada')->sole()->detalles)->toBe(['ruta' => $this->ruta->id])
        ->and(AuditLog::where('accion', 'choferes_listados')->count())->toBe(1);
});

test('cada descarga de licencia por un administrador queda auditada', function () {
    LicenciaArchivo::create(['chofer_id' => $this->chofer->id, 'contenido' => base64_encode('%PDF-1.4 prueba')]);
    $this->chofer->update(['licencia_archivo_path' => 'db:'.$this->chofer->id, 'licencia_archivo_nombre' => 'licencia.pdf']);

    $admin = $this->actingAs($this->adminUser, 'sanctum');
    $admin->get("/api/v1/choferes/{$this->chofer->id}/licencia/archivo");
    $admin->get("/api/v1/choferes/{$this->chofer->id}/licencia/archivo");

    expect(AuditLog::where('accion', 'licencia_descargada_admin')->count())->toBe(2);
});

test('una consulta rechazada no se audita como acceso', function () {
    $this->actingAs($this->chofer->user, 'sanctum')->getJson('/api/v1/gps/flota')->assertForbidden();

    expect(AuditLog::where('accion', 'flota_gps_consultada')->exists())->toBeFalse();
});

// --- Acceso y portabilidad --------------------------------------------------

test('el chofer descarga todos sus datos en JSON', function () {
    NotificacionChofer::crear($this->chofer, NotificacionChofer::TIPO_CUENTA_REACTIVADA, 'Hola', 'Mensaje');

    $respuesta = $this->actingAs($this->chofer->user, 'sanctum')->getJson('/api/v1/chofer/mis-datos');

    $respuesta->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.perfil.nombre', 'Juana Pérez')
        ->assertJsonPath('data.perfil.telefono', '+56911112222')
        ->assertJsonPath('data.cuenta.email', $this->chofer->user->email)
        ->assertJsonCount(1, 'data.rutas')
        ->assertJsonCount(1, 'data.telemetria_gps')
        ->assertJsonCount(1, 'data.notificaciones');
    expect($respuesta->headers->get('Content-Disposition'))->toContain('attachment; filename="mis-datos-ecoruta-')
        ->and(AuditLog::where('accion', 'datos_titular_exportados')->exists())->toBeTrue();
});

test('un chofer desactivado igual puede descargar sus datos', function () {
    $this->chofer->user->update(['is_active' => false]);

    $this->actingAs($this->chofer->user, 'sanctum')->getJson('/api/v1/chofer/mis-datos')->assertOk();
});

test('un administrador no usa el endpoint de datos del titular', function () {
    $this->actingAs($this->adminUser, 'sanctum')->getJson('/api/v1/chofer/mis-datos')->assertForbidden();
});

// --- Supresión (anonimización) ---------------------------------------------

test('el administrador anonimiza a un chofer desactivado', function () {
    $this->chofer->user->update(['is_active' => false]);
    LicenciaArchivo::create(['chofer_id' => $this->chofer->id, 'contenido' => 'x']);
    $user = $this->chofer->user;

    $this->actingAs($this->adminUser, 'sanctum')
        ->postJson("/api/v1/choferes/{$this->chofer->id}/anonimizar", ['motivo' => 'solicitud_titular', 'confirmacion' => 'ANONIMIZAR'])
        ->assertOk()
        ->assertJsonPath('data.nombre', 'Chofer anonimizado')
        ->assertJsonPath('data.telefono', null);

    $chofer = $this->chofer->fresh();
    expect($chofer->estaAnonimizado())->toBeTrue()
        ->and($chofer->rut_hash)->toBe('anonimizado:'.$chofer->id)
        ->and($user->fresh()->email)->toEndWith('@anonimizado.invalid')
        ->and($user->fresh()->is_active)->toBeFalse()
        ->and(TelemetriaGps::where('chofer_id', $chofer->id)->exists())->toBeFalse()
        ->and(LicenciaArchivo::where('chofer_id', $chofer->id)->exists())->toBeFalse()
        ->and(Ruta::where('chofer_id', $chofer->id)->count())->toBe(1)
        ->and($this->camion->fresh()->chofer_actual_id)->toBeNull()
        ->and(AuditLog::where('accion', 'chofer_anonimizado')->sole()->detalles)
        ->toEqual(['chofer_id' => $chofer->id, 'motivo_codigo' => 'solicitud_titular']);
});

test('no se anonimiza un chofer activo, con ruta activa o sin confirmar', function () {
    $admin = $this->actingAs($this->adminUser, 'sanctum');
    $url = "/api/v1/choferes/{$this->chofer->id}/anonimizar";
    $cuerpo = ['motivo' => 'otro', 'confirmacion' => 'ANONIMIZAR'];

    $admin->postJson($url, $cuerpo)->assertConflict();

    $this->chofer->user->update(['is_active' => false]);
    $admin->postJson($url, ['motivo' => 'otro', 'confirmacion' => 'si'])->assertUnprocessable();
    $admin->postJson($url, ['motivo' => 'texto libre', 'confirmacion' => 'ANONIMIZAR'])->assertUnprocessable();

    $this->ruta->update(['estado' => Ruta::ESTADO_PLANIFICADA]);
    $admin->postJson($url, $cuerpo)->assertConflict();

    expect($this->chofer->fresh()->estaAnonimizado())->toBeFalse();
});

test('un chofer anonimizado no se reactiva, edita ni anonimiza de nuevo', function () {
    $this->chofer->user->update(['is_active' => false]);
    $admin = $this->actingAs($this->adminUser, 'sanctum');
    $admin->postJson("/api/v1/choferes/{$this->chofer->id}/anonimizar", ['motivo' => 'otro', 'confirmacion' => 'ANONIMIZAR'])->assertOk();

    $admin->postJson("/api/v1/choferes/{$this->chofer->id}/reactivar")->assertConflict();
    $admin->putJson("/api/v1/choferes/{$this->chofer->id}", ['telefono' => '+56900000000'])->assertConflict();
    $admin->postJson("/api/v1/choferes/{$this->chofer->id}/anonimizar", ['motivo' => 'otro', 'confirmacion' => 'ANONIMIZAR'])->assertConflict();
});

test('un chofer no puede anonimizar cuentas', function () {
    $this->actingAs($this->chofer->user, 'sanctum')
        ->postJson("/api/v1/choferes/{$this->chofer->id}/anonimizar", ['motivo' => 'otro', 'confirmacion' => 'ANONIMIZAR'])
        ->assertForbidden();
});

// --- Aviso de privacidad ----------------------------------------------------

test('el aviso de privacidad es público y versionado', function () {
    $this->getJson('/api/v1/auth/aviso-privacidad')
        ->assertOk()
        ->assertJsonPath('data.version', config('privacidad.version'))
        ->assertJsonPath('data.responsable', config('privacidad.responsable'))
        ->assertJsonStructure(['data' => ['secciones' => [['titulo', 'texto']]]]);
});

test('el usuario acusa recibo del aviso vigente y queda auditado', function () {
    $user = $this->chofer->user;
    $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/me')->assertJsonPath('data.aviso_privacidad.pendiente', true);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/auth/aviso-privacidad/acuse', ['version' => config('privacidad.version')])
        ->assertOk()
        ->assertJsonPath('data.version', config('privacidad.version'));

    $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/auth/me')->assertJsonPath('data.aviso_privacidad.pendiente', false);
    expect(AuditLog::where('accion', 'aviso_privacidad_acusado')->count())->toBe(1);
});

test('no se acusa recibo de una versión que no es la vigente', function () {
    $this->actingAs($this->chofer->user, 'sanctum')
        ->postJson('/api/v1/auth/aviso-privacidad/acuse', ['version' => '1999-01-01'])
        ->assertUnprocessable();

    config(['privacidad.version' => '2027-01-01']);
    expect($this->chofer->user->fresh()->avisoPrivacidadPendiente())->toBeTrue();
});
