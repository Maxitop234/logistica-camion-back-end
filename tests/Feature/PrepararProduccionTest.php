<?php

use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\LicenciaArchivo;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\Sector;
use App\Models\User;
use App\Services\Produccion\PreparadorDeProduccion;
use Illuminate\Support\Facades\Hash;

function sembrarDemo(): array
{
    $sector = Sector::factory()->dias([2, 4])->create();
    $real = Punto::factory()->create(['sector_id' => $sector->id, 'codigo_externo' => 'REAL-1', 'origen_actualizacion' => 'sensor_iot']);
    $prueba = Punto::factory()->create(['codigo_externo' => null]);
    $demo = User::factory()->create(['email' => 'admin@demo.ecoruta.cl', 'role' => 'administrador', 'cuenta_protegida' => true]);
    $chofer = Chofer::factory()->create(['licencia_estado' => Chofer::LICENCIA_VERIFICADA]);
    $camion = Camion::factory()->create(['chofer_actual_id' => $chofer->id]);
    Ruta::create([
        'camion_id' => $camion->id,
        'chofer_id' => $chofer->id,
        'fecha_programada' => '2026-12-01',
        'estado' => Ruta::ESTADO_COMPLETADA,
        'total_puntos_evaluados' => 1,
        'puntos_incluidos_count' => 1,
        'puntos_excluidos_count' => 0,
        'distancia_estimada_km' => 1.7,
        'duracion_estimada_min' => 10,
    ]);
    LicenciaArchivo::create(['chofer_id' => $chofer->id, 'contenido' => '%PDF-demo']);
    // La auditoría es inmutable por trigger: el preparador la vacía con TRUNCATE.
    AuditLog::create(['user_id' => $demo->id, 'accion' => 'login']);

    return compact('sector', 'real', 'prueba', 'demo');
}

it('deja solo las tres cuentas, los puntos reales sin medición y nada de historial', function () {
    $d = sembrarDemo();

    app(PreparadorDeProduccion::class)->ejecutar('Clave-Interna-26');

    expect(User::orderBy('email')->pluck('email')->all())->toBe([
        'admin@ecoruta.cl', 'maximiliano.gonzalez@ecoruta.cl', 'nelson.ponce@ecoruta.cl',
    ])
        ->and(User::where('cuenta_protegida', true)->count())->toBe(0)
        ->and(User::where('debe_cambiar_password', true)->count())->toBe(0)
        ->and(Chofer::count())->toBe(2)
        ->and(Chofer::where('licencia_estado', Chofer::LICENCIA_PENDIENTE)->whereNull('licencia_archivo_path')->count())->toBe(2)
        ->and(Camion::count())->toBe(0)
        ->and(Ruta::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0)
        ->and(LicenciaArchivo::count())->toBe(0)
        ->and(Punto::pluck('id')->all())->toBe([$d['real']->id])
        ->and(Sector::whereKey($d['sector']->id)->exists())->toBeTrue();

    $punto = $d['real']->fresh();
    expect($punto->estado_llenado)->toBeNull()
        ->and($punto->porcentaje_llenado)->toBeNull()
        ->and($punto->estado_vigente_hasta)->toBeNull()
        ->and($punto->origen_actualizacion)->toBeNull()
        ->and($punto->sector_id)->toBe($d['sector']->id);

    $nelson = User::where('email', 'nelson.ponce@ecoruta.cl')->first();
    expect(Hash::check('Clave-Interna-26', $nelson->password))->toBeTrue()
        ->and($nelson->chofer->nombre_cifrado)->toBe('Nelson Ponce')
        ->and($nelson->chofer->rut_hash)->toBe(Chofer::hashRut('11.111.111-1'))
        ->and(User::where('email', 'admin@ecoruta.cl')->first()->administrador->nombre_completo)->toBe('Administrador EcoRuta');
});

it('es idempotente: una segunda ejecución restablece la contraseña y vacía el historial', function () {
    sembrarDemo();
    $preparador = app(PreparadorDeProduccion::class);
    $preparador->ejecutar('Clave-Interna-26');

    User::query()->update(['debe_cambiar_password' => true, 'password' => 'otra-Clave-123']);
    AuditLog::create(['user_id' => User::first()->id, 'accion' => 'login']);

    $preparador->ejecutar('Clave-Interna-26');

    expect(User::where('debe_cambiar_password', true)->count())->toBe(0)
        ->and(User::count())->toBe(3)
        ->and(Hash::check('Clave-Interna-26', User::first()->password))->toBeTrue()
        ->and(AuditLog::count())->toBe(0)
        ->and(Chofer::count())->toBe(2);
});

it('no cambia nada si la contraseña es demasiado corta', function () {
    sembrarDemo();

    expect(fn () => app(PreparadorDeProduccion::class)->ejecutar('corta'))->toThrow(RuntimeException::class);

    expect(User::where('email', 'admin@demo.ecoruta.cl')->exists())->toBeTrue()
        ->and(Ruta::count())->toBe(1);
});

it('el comando exige la contraseña y no pide nada por terminal', function () {
    config(['app.demo_mode' => false]);
    sembrarDemo();

    $this->artisan('ecoruta:preparar-produccion', ['--force' => true])->assertFailed();
    expect(Ruta::count())->toBe(1);

    $this->artisan('ecoruta:preparar-produccion', ['--force' => true, '--password' => 'Clave-Interna-26'])->assertSuccessful();
    expect(Ruta::count())->toBe(0)->and(User::count())->toBe(3);
});

it('con --dry-run solo muestra los conteos', function () {
    config(['app.demo_mode' => false]);
    sembrarDemo();

    $this->artisan('ecoruta:preparar-produccion', ['--dry-run' => true])
        ->expectsOutputToContain('Modo de prueba')
        ->assertSuccessful();

    expect(Ruta::count())->toBe(1)->and(Camion::count())->toBe(1);
});

it('se niega con APP_DEMO_MODE=true', function () {
    config(['app.demo_mode' => true]);

    $this->artisan('ecoruta:preparar-produccion', ['--dry-run' => true])->assertFailed();
});

it('los comandos de demo no corren con APP_ENV=production', function () {
    $this->app['env'] = 'production';
    config(['app.demo_mode' => false]);

    $this->artisan('ecoruta:generar-historial')->assertFailed();
    $this->artisan('ecoruta:simular-sensores')->assertFailed();
});
