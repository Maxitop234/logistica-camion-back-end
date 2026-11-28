<?php

use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Dispositivo;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use App\Services\PuntoTelemetryService;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'administrador']);
    $this->chofer = Chofer::factory()->create(['nombre_cifrado' => 'Chofer Ejemplo']);
    $this->camion = Camion::factory()->create(['chofer_actual_id' => $this->chofer->id]);
    $this->punto = Punto::factory()->lleno()->create();
    $this->libre = Punto::factory()->create();
    $this->ruta = Ruta::create([
        'chofer_id' => $this->chofer->id, 'camion_id' => $this->camion->id,
        'fecha_programada' => '2026-11-28', 'estado' => Ruta::ESTADO_PLANIFICADA,
    ]);
    $this->parada = $this->ruta->paradas()->create([
        'punto_id' => $this->punto->id, 'orden_parada' => 1,
        'estado_llenado_inicial' => 'lleno', 'estado_parada' => RutaPunto::ESTADO_PENDIENTE,
    ]);
    Sanctum::actingAs($this->admin);
});

it('informa la ruta del punto al administrador', function () {
    $this->getJson("/api/v1/puntos/{$this->punto->id}")
        ->assertOk()
        ->assertJsonPath('data.en_ruta.ruta_id', $this->ruta->id)
        ->assertJsonPath('data.en_ruta.chofer', 'Chofer Ejemplo')
        ->assertJsonPath('data.en_ruta.patente', $this->camion->patente);
    $this->getJson("/api/v1/puntos/{$this->libre->id}")->assertJsonPath('data.en_ruta', null);
});

it('bloquea editar, ajustar el nivel y desactivar un punto en ruta', function () {
    $motivo = "En la ruta #{$this->ruta->id} de (Chofer Ejemplo)";

    foreach ([['nombre' => 'Otro'], ['porcentaje_llenado' => 5], ['estado_llenado' => 'vacio']] as $cambio) {
        expect($this->putJson("/api/v1/puntos/{$this->punto->id}", $cambio)->assertStatus(409)->json('message'))->toStartWith($motivo);
    }
    $this->deleteJson("/api/v1/puntos/{$this->punto->id}")->assertStatus(409);
    config(['app.demo_mode' => true]);
    $this->postJson("/api/v1/puntos/{$this->punto->id}/simular-lectura", ['porcentaje_llenado' => 10])->assertStatus(409);

    expect($this->punto->fresh())->activo->toBeTrue()->porcentaje_llenado->toBe(95);
});

it('bloquea mover o quitar el sensor de un punto en ruta', function () {
    $propio = Dispositivo::factory()->create(['punto_id' => $this->punto->id]);
    $otro = Dispositivo::factory()->create(['punto_id' => Punto::factory()->create()->id]);

    $this->postJson("/api/v1/dispositivos/{$propio->id}/desvincular")->assertStatus(409);
    $this->postJson("/api/v1/dispositivos/{$propio->id}/mover", ['punto_id' => $this->libre->id])->assertStatus(409);
    $this->postJson("/api/v1/dispositivos/{$otro->id}/mover", ['punto_id' => $this->punto->id])->assertStatus(409);
});

it('las lecturas automáticas del sensor siguen actualizando el nivel', function () {
    app(PuntoTelemetryService::class)->registrarLectura(punto: $this->punto, origen: Punto::ORIGEN_SENSOR_IOT, porcentajeDirecto: 40);

    expect($this->punto->fresh()->porcentaje_llenado)->toBe(40);
});

it('se libera al recolectarlo o al cancelar la ruta', function () {
    $this->parada->update(['estado_parada' => RutaPunto::ESTADO_RECOLECTADO]);
    $this->putJson("/api/v1/puntos/{$this->punto->id}", ['porcentaje_llenado' => 5])->assertOk();

    $this->parada->update(['estado_parada' => RutaPunto::ESTADO_PENDIENTE]);
    $this->ruta->update(['estado' => Ruta::ESTADO_CANCELADA]);
    $this->deleteJson("/api/v1/puntos/{$this->punto->id}")->assertOk();
});

it('solo el chofer asignado ve el punto en ruta en su lista', function () {
    Sanctum::actingAs($this->chofer->user);
    $propios = $this->getJson('/api/v1/chofer/puntos')->assertOk()->json('data');
    expect(array_column($propios, 'id'))->toContain($this->punto->id, $this->libre->id);

    Sanctum::actingAs(Chofer::factory()->create()->user);
    $ajenos = $this->getJson('/api/v1/chofer/puntos')->assertOk()->json('data');
    expect(array_column($ajenos, 'id'))->toBe([$this->libre->id]);
    $this->getJson("/api/v1/puntos/{$this->punto->id}")->assertForbidden();

    $this->parada->update(['estado_parada' => RutaPunto::ESTADO_RECOLECTADO]);
    expect(array_column($this->getJson('/api/v1/chofer/puntos')->json('data'), 'id'))->toContain($this->punto->id);
});
