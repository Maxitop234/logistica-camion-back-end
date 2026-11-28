<?php

use App\Models\Camion;
use App\Models\User;
use App\Services\KpiCalculatorService;
use App\Support\DiaDeNegocio;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 15:00:00', 'UTC'));
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
});

function arriendoDe(Camion $camion, string $desde, string $hasta): array
{
    return app(KpiCalculatorService::class)->arriendoEnPeriodo(
        $camion->fresh()->load('arriendos'),
        Carbon::parse($desde)->startOfDay(),
        Carbon::parse($hasta)->endOfDay(),
        1000.0,
    );
}

it('un cambio de hoy no altera el costo de los días anteriores', function () {
    $camion = Camion::factory()->create(['arrendado' => true, 'costo_arriendo_diario' => 100, 'created_at' => '2026-11-01']);

    $this->travelTo(Carbon::parse('2026-11-25 15:00:00', 'UTC'));
    $this->patchJson("/api/v1/camiones/{$camion->id}", ['costo_arriendo_diario' => 500])->assertOk();

    expect(arriendoDe($camion, '2026-11-20', '2026-11-24'))->toMatchArray(['dias' => 5, 'costo' => 500.0])
        ->and(arriendoDe($camion, '2026-11-24', '2026-11-25')['costo'])->toBe(600.0)
        ->and($camion->arriendos()->count())->toBe(2)
        ->and(DiaDeNegocio::hoy()->format('Y-m-d'))->toBe('2026-11-25');
});

it('un camión propio no tiene costo de arriendo desde que cambia', function () {
    $camion = Camion::factory()->create(['arrendado' => true, 'costo_arriendo_diario' => 100, 'created_at' => '2026-11-01']);

    $this->travelTo(Carbon::parse('2026-11-25 15:00:00', 'UTC'));
    $this->patchJson("/api/v1/camiones/{$camion->id}", ['arrendado' => false, 'costo_arriendo_diario' => 900])
        ->assertOk()
        ->assertJsonPath('data.arrendado', false)
        ->assertJsonPath('data.costo_arriendo_diario', null);

    expect(arriendoDe($camion, '2026-11-24', '2026-11-26'))->toMatchArray(['dias' => 1, 'costo' => 100.0]);
});

it('actualiza varios camiones a la vez y solo los elegidos', function () {
    [$uno, $dos, $otro] = Camion::factory()->count(3)->create(['capacidad_kg' => 1000])->all();

    $this->patchJson('/api/v1/camiones/masivo', [
        'camion_ids' => [$uno->id, $dos->id],
        'capacidad_kg' => 3500,
        'arrendado' => true,
        'costo_arriendo_diario' => 80000,
    ])->assertOk()->assertJsonCount(3, 'data');

    expect((float) $uno->fresh()->capacidad_kg)->toBe(3500.0)
        ->and($dos->fresh()->costo_arriendo_diario)->toBe(80000)
        ->and((float) $otro->fresh()->capacidad_kg)->toBe(1000.0);
});

it('valida la actualización masiva y la limita al administrador', function () {
    $camion = Camion::factory()->create();

    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [$camion->id]])->assertUnprocessable();
    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [999999], 'capacidad_kg' => 10])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create(['role' => 'chofer']));
    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [$camion->id], 'capacidad_kg' => 10])->assertForbidden();
});
