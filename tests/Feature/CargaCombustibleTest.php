<?php

use App\Models\Camion;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\Ruta;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 18:00:00', 'UTC'));
    $this->chofer = Chofer::factory()->create();
    $this->camion = Camion::factory()->create(['chofer_actual_id' => $this->chofer->id, 'created_at' => '2026-11-01']);
});

function cargaDeEjemplo(array $cambios = []): array
{
    return [
        'sync_uuid' => (string) Str::uuid(),
        'tipo' => 'diesel',
        'precio_litro' => 1250,
        'monto' => 50000,
        'cargada_en' => '2026-11-20T15:00:00Z',
        ...$cambios,
    ];
}

it('registra la carga en el camión asignado, calcula los litros y no duplica', function () {
    Sanctum::actingAs($this->chofer->user);
    $datos = cargaDeEjemplo(['camion_id' => 999999]);

    $this->postJson('/api/v1/chofer/cargas-combustible', $datos)
        ->assertCreated()
        ->assertJsonPath('data.camion_id', $this->camion->id)
        ->assertJsonPath('data.litros', 40);
    $this->postJson('/api/v1/chofer/cargas-combustible', $datos)->assertOk();

    expect(CargaCombustible::count())->toBe(1);
});

it('usa el camión de la ruta del día antes que el asignado', function () {
    $otro = Camion::factory()->create();
    Ruta::create([
        'camion_id' => $otro->id,
        'chofer_id' => $this->chofer->id,
        'fecha_programada' => '2026-11-20',
        'estado' => Ruta::ESTADO_EN_CURSO,
    ]);
    Sanctum::actingAs($this->chofer->user);

    $this->postJson('/api/v1/chofer/cargas-combustible', cargaDeEjemplo())
        ->assertCreated()
        ->assertJsonPath('data.camion_id', $otro->id);
});

it('rechaza datos inválidos y choferes sin camión', function (array $cambios) {
    Sanctum::actingAs($this->chofer->user);

    $this->postJson('/api/v1/chofer/cargas-combustible', cargaDeEjemplo($cambios))->assertUnprocessable();
})->with([
    'tipo desconocido' => [['tipo' => 'parafina']],
    'precio cero' => [['precio_litro' => 0]],
    'monto negativo' => [['monto' => -1000]],
    'fecha futura' => [['cargada_en' => '2027-01-01T00:00:00Z']],
]);

it('no deja registrar sin camión', function () {
    Sanctum::actingAs(Chofer::factory()->create()->user);

    $this->postJson('/api/v1/chofer/cargas-combustible', cargaDeEjemplo())->assertUnprocessable();
});

it('solo el administrador ve las cargas del camión y los KPI usan las cargas reales', function () {
    Ruta::create([
        'camion_id' => $this->camion->id,
        'chofer_id' => $this->chofer->id,
        'fecha_programada' => '2026-11-19',
        'estado' => Ruta::ESTADO_COMPLETADA,
        'distancia_real_km' => 160,
    ]);
    Sanctum::actingAs($this->chofer->user);
    $this->postJson('/api/v1/chofer/cargas-combustible', cargaDeEjemplo())->assertCreated();
    $this->getJson("/api/v1/camiones/{$this->camion->id}/cargas-combustible")->assertForbidden();

    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
    $this->getJson("/api/v1/camiones/{$this->camion->id}/cargas-combustible")
        ->assertOk()
        ->assertJsonPath('data.0.monto', 50000);

    $kpis = collect($this->getJson('/api/v1/kpis/dashboard?fecha_inicio=2026-11-01&fecha_fin=2026-11-20')->json('data.kpis'))->keyBy('id');

    // 160 km ÷ 40 L cargados.
    expect($kpis['KPI-12']['valor'])->toEqual(4.0)
        ->and(collect($kpis['KPI-11']['metricas_usadas'])->pluck('nombre'))->toContain('Precio por litro (cargas reales)');
});
