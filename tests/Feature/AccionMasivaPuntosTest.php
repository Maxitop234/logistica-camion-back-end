<?php

use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Dispositivo;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\Sector;
use App\Models\SolicitudPunto;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'administrador']);
    Sanctum::actingAs($this->admin);
});

/** Deja el punto en una ruta del estado indicado. */
function enRuta(Punto $punto, string $estado = Ruta::ESTADO_PLANIFICADA): Ruta
{
    $chofer = Chofer::factory()->create(['nombre_cifrado' => 'Chofer Ejemplo']);
    $ruta = Ruta::create([
        'chofer_id' => $chofer->id,
        'camion_id' => Camion::factory()->create(['chofer_actual_id' => $chofer->id])->id,
        'fecha_programada' => '2026-11-28',
        'estado' => $estado,
    ]);
    $ruta->paradas()->create([
        'punto_id' => $punto->id, 'orden_parada' => 1,
        'estado_llenado_inicial' => 'lleno', 'estado_parada' => RutaPunto::ESTADO_PENDIENTE,
    ]);

    return $ruta;
}

function masivo(array $datos)
{
    return test()->postJson('/api/v1/puntos/masivo', $datos);
}

it('elimina solo los puntos sin historial', function () {
    $nuevo = Punto::factory()->create();
    $conRuta = Punto::factory()->create();
    enRuta($conRuta, Ruta::ESTADO_COMPLETADA);
    $conLectura = Punto::factory()->create();
    $conLectura->lecturas()->create(['origen' => 'manual', 'porcentaje_llenado' => 50, 'estado_llenado' => 'medio']);
    $conSensor = Punto::factory()->create();
    Dispositivo::factory()->create(['punto_id' => $conSensor->id]);
    $deSolicitud = Punto::factory()->create();
    SolicitudPunto::create([
        'chofer_id' => Chofer::factory()->create()->id, 'nombre' => 'Propuesto', 'direccion' => 'Calle 1',
        'latitud' => -38.73, 'longitud' => -72.6, 'estado' => 'aprobada', 'punto_creado_id' => $deSolicitud->id,
    ]);
    $ids = [$nuevo->id, $conRuta->id, $conLectura->id, $conSensor->id, $deSolicitud->id];

    masivo(['accion' => 'eliminar', 'punto_ids' => $ids])
        ->assertOk()
        ->assertJsonPath('data.aplicados', [$nuevo->id])
        ->assertJsonPath('data.desactivados', [])
        ->assertJsonCount(4, 'data.omitidos')
        ->assertJsonPath('data.omitidos.0.codigo', 'con_historial')
        ->assertJsonPath('data.omitidos.0.motivo', 'Tiene historial: estuvo en rutas');

    expect(Punto::find($nuevo->id))->toBeNull()
        ->and(Punto::whereKey($ids)->where('activo', true)->count())->toBe(4)
        ->and(AuditLog::where('accion', 'punto_eliminado')->count())->toBe(1);
});

it('al eliminar puede desactivar los que tienen historial', function () {
    $nuevo = Punto::factory()->create();
    $conRuta = Punto::factory()->create();
    enRuta($conRuta, Ruta::ESTADO_COMPLETADA);

    masivo(['accion' => 'eliminar', 'punto_ids' => [$nuevo->id, $conRuta->id], 'desactivar_con_historial' => true])
        ->assertOk()
        ->assertJsonPath('data.aplicados', [$nuevo->id])
        ->assertJsonPath('data.desactivados', [$conRuta->id]);

    expect($conRuta->fresh()->activo)->toBeFalse()
        ->and(AuditLog::where('accion', 'punto_desactivado')->count())->toBe(1);
});

it('desactiva y reactiva en lote registrando cada cambio', function () {
    $puntos = Punto::factory()->count(3)->create();
    $yaInactivo = Punto::factory()->create(['activo' => false]);
    $ids = [...$puntos->modelKeys(), $yaInactivo->id];

    masivo(['accion' => 'desactivar', 'punto_ids' => $ids])
        ->assertOk()
        ->assertJsonCount(3, 'data.aplicados')
        ->assertJsonPath('data.omitidos.0.codigo', 'sin_cambios');

    expect(Punto::where('activo', true)->count())->toBe(0)
        ->and(AuditLog::where('accion', 'punto_desactivado')->count())->toBe(3);

    masivo(['accion' => 'reactivar', 'punto_ids' => $ids])->assertOk()->assertJsonCount(4, 'data.aplicados');
    expect(Punto::where('activo', true)->count())->toBe(4);
});

it('excluye de cualquier acción los puntos en una ruta planificada o en curso', function (array $extra) {
    $ocupado = Punto::factory()->create(['tipo_punto' => 'calle']);
    $ruta = enRuta($ocupado, Ruta::ESTADO_EN_CURSO);
    if ($extra['accion'] === 'cambiar_sector') {
        $extra['sector_id'] = Sector::factory()->create()->id;
    }
    $antes = $ocupado->fresh()->getAttributes();

    masivo([...$extra, 'punto_ids' => [$ocupado->id], 'desactivar_con_historial' => true])
        ->assertOk()
        ->assertJsonPath('data.aplicados', [])
        ->assertJsonPath('data.desactivados', [])
        ->assertJsonPath('data.omitidos.0.codigo', 'en_ruta')
        ->assertJsonPath('data.omitidos.0.motivo', "En la ruta #{$ruta->id} de (Chofer Ejemplo)");

    expect($ocupado->fresh()->getAttributes())->toBe($antes);
})->with([
    'desactivar' => [['accion' => 'desactivar']],
    'reactivar' => [['accion' => 'reactivar']],
    'eliminar' => [['accion' => 'eliminar']],
    'sector' => [['accion' => 'cambiar_sector']],
    'tipo' => [['accion' => 'cambiar_tipo', 'tipo_punto' => 'condominio']],
]);

it('cambia el sector y el tipo', function () {
    $sector = Sector::factory()->create();
    $punto = Punto::factory()->create(['tipo_punto' => 'calle']);

    masivo(['accion' => 'cambiar_sector', 'punto_ids' => [$punto->id], 'sector_id' => $sector->id])->assertOk();
    masivo(['accion' => 'cambiar_tipo', 'punto_ids' => [$punto->id], 'tipo_punto' => 'condominio'])->assertOk();

    expect($punto->fresh())->sector_id->toBe($sector->id)->tipo_punto->toBe('condominio')
        ->and(AuditLog::where('accion', 'punto_actualizado')->count())->toBe(2);
});

it('con simular no modifica nada', function () {
    $punto = Punto::factory()->create();

    masivo(['accion' => 'eliminar', 'punto_ids' => [$punto->id], 'simular' => true])
        ->assertOk()
        ->assertJsonPath('data.simulado', true)
        ->assertJsonPath('data.aplicados', [$punto->id]);

    expect(Punto::find($punto->id))->not->toBeNull()->and(AuditLog::count())->toBe(0);
});

it('valida la solicitud', function () {
    $punto = Punto::factory()->create();

    masivo(['accion' => 'borrar_todo', 'punto_ids' => [$punto->id]])->assertUnprocessable();
    masivo(['accion' => 'desactivar', 'punto_ids' => []])->assertUnprocessable();
    masivo(['accion' => 'desactivar', 'punto_ids' => [$punto->id, 999999]])->assertUnprocessable();
    masivo(['accion' => 'cambiar_sector', 'punto_ids' => [$punto->id]])->assertUnprocessable();
    masivo(['accion' => 'cambiar_tipo', 'punto_ids' => [$punto->id]])->assertUnprocessable();

    expect($punto->fresh()->activo)->toBeTrue();
});

it('solo la usa un administrador', function () {
    $punto = Punto::factory()->create();

    Sanctum::actingAs(Chofer::factory()->create()->user);
    masivo(['accion' => 'desactivar', 'punto_ids' => [$punto->id]])->assertForbidden();

    app('auth')->forgetGuards();
    masivo(['accion' => 'desactivar', 'punto_ids' => [$punto->id]])->assertUnauthorized();

    expect($punto->fresh()->activo)->toBeTrue();
});
