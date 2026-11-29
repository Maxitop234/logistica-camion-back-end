<?php

use App\Enums\PeriodoDeArriendo;
use App\Models\Camion;
use App\Models\User;
use App\Services\KpiCalculatorService;
use App\Support\DiaDeNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    $camion = Camion::factory()->create(['arrendado' => true, 'arriendo_monto' => 100, 'created_at' => '2026-11-01']);

    $this->travelTo(Carbon::parse('2026-11-25 15:00:00', 'UTC'));
    $this->patchJson("/api/v1/camiones/{$camion->id}", ['arriendo_monto' => 500])->assertOk();

    expect(arriendoDe($camion, '2026-11-20', '2026-11-24'))->toMatchArray(['dias' => 5, 'costo' => 500.0])
        ->and(arriendoDe($camion, '2026-11-24', '2026-11-25')['costo'])->toBe(600.0)
        ->and($camion->arriendos()->count())->toBe(2)
        ->and(DiaDeNegocio::hoy()->format('Y-m-d'))->toBe('2026-11-25');
});

it('un camión propio no tiene costo de arriendo desde que cambia', function () {
    $camion = Camion::factory()->create(['arrendado' => true, 'arriendo_monto' => 100, 'created_at' => '2026-11-01']);

    $this->travelTo(Carbon::parse('2026-11-25 15:00:00', 'UTC'));
    $this->patchJson("/api/v1/camiones/{$camion->id}", ['arrendado' => false, 'arriendo_monto' => 900])
        ->assertOk()
        ->assertJsonPath('data.arrendado', false)
        ->assertJsonPath('data.arriendo_monto', null);

    expect(arriendoDe($camion, '2026-11-24', '2026-11-26'))->toMatchArray(['dias' => 1, 'costo' => 100.0]);
});

it('actualiza varios camiones a la vez y solo los elegidos', function () {
    [$uno, $dos, $otro] = Camion::factory()->count(3)->create(['capacidad_kg' => 1000])->all();

    $this->patchJson('/api/v1/camiones/masivo', [
        'camion_ids' => [$uno->id, $dos->id],
        'capacidad_kg' => 3500,
        'arrendado' => true,
        'arriendo_monto' => 80000,
        'arriendo_periodo' => 'dia',
    ])->assertOk()->assertJsonCount(3, 'data');

    expect((float) $uno->fresh()->capacidad_kg)->toBe(3500.0)
        ->and($dos->fresh()->arriendo_monto)->toBe(80000)
        ->and((float) $otro->fresh()->capacidad_kg)->toBe(1000.0);
});

it('valida la actualización masiva y la limita al administrador', function () {
    $camion = Camion::factory()->create();

    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [$camion->id]])->assertUnprocessable();
    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [999999], 'capacidad_kg' => 10])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create(['role' => 'chofer']));
    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [$camion->id], 'capacidad_kg' => 10])->assertForbidden();
});

it('convierte el monto a costo diario según el periodo', function () {
    expect(PeriodoDeArriendo::Dia->costoDiario(95000, '2026-02-10'))->toBe(95000.0)
        ->and(PeriodoDeArriendo::Semana->costoDiario(700000, '2026-02-10'))->toBe(100000.0)
        ->and(PeriodoDeArriendo::Mes->costoDiario(2800000, '2026-02-10'))->toBe(100000.0)
        ->and(PeriodoDeArriendo::Mes->costoDiario(3100000, '2026-12-10'))->toBe(100000.0);
});

it('un período que cruza dos meses reparte el monto mensual según cada mes', function () {
    $camion = Camion::factory()->create(['arriendo_monto' => 840000, 'arriendo_periodo' => 'mes', 'created_at' => '2026-01-01']);

    // 2 días de febrero (28 días) y 3 de marzo (31 días).
    $arriendo = arriendoDe($camion, '2026-02-27', '2026-03-03');

    expect($arriendo['dias'])->toBe(5)
        ->and(round($arriendo['costo'], 2))->toBe(round(2 * 30000 + 3 * 840000 / 31, 2));
});

it('un cambio de tarifa a mitad del período usa cada tarifa en sus fechas', function () {
    $camion = Camion::factory()->create(['arriendo_monto' => 1000, 'created_at' => '2026-11-01']);

    $this->travelTo(Carbon::parse('2026-11-23 15:00:00', 'UTC'));
    $this->patchJson("/api/v1/camiones/{$camion->id}", ['arriendo_monto' => 14000, 'arriendo_periodo' => 'semana'])
        ->assertOk()
        ->assertJsonPath('data.arriendo_periodo', 'semana');

    expect(arriendoDe($camion, '2026-11-21', '2026-11-24'))->toMatchArray(['dias' => 4, 'costo' => 6000.0])
        ->and($camion->arriendos()->orderByDesc('id')->first())
        ->monto->toBe(14000)->periodo->toBe('semana')->vigente_desde->format('Y-m-d')->toBe('2026-11-23');
});

it('un camión de baja no suma desde esa fecha, tampoco tras reactivarlo', function () {
    $camion = Camion::factory()->create(['arriendo_monto' => 100, 'created_at' => '2026-11-01']);

    $this->travelTo(Carbon::parse('2026-11-23 15:00:00', 'UTC'));
    $this->deleteJson("/api/v1/camiones/{$camion->id}")->assertNoContent();
    expect(arriendoDe($camion, '2026-11-20', '2026-11-26')['dias'])->toBe(3);

    $this->travelTo(Carbon::parse('2026-11-26 15:00:00', 'UTC'));
    $this->patchJson("/api/v1/camiones/{$camion->id}", ['estado_operativo' => 'disponible'])->assertOk();

    // 20, 21 y 22 antes de la baja; 26 desde la reactivación.
    expect(arriendoDe($camion, '2026-11-20', '2026-11-26'))->toMatchArray(['dias' => 4, 'costo' => 400.0]);
});

it('un camión propio no suma arriendo', function () {
    $camion = Camion::factory()->create(['arrendado' => false, 'created_at' => '2026-11-01']);

    expect(arriendoDe($camion, '2026-11-01', '2026-11-20'))->toMatchArray(['dias' => 0, 'costo' => 0.0]);
});

it('la masiva exige monto y periodo juntos', function () {
    $camion = Camion::factory()->create();

    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [$camion->id], 'arriendo_monto' => 10])
        ->assertUnprocessable()->assertJsonValidationErrorFor('arriendo_periodo');
    $this->patchJson('/api/v1/camiones/masivo', ['camion_ids' => [$camion->id], 'arriendo_periodo' => 'mes'])
        ->assertUnprocessable()->assertJsonValidationErrorFor('arriendo_monto');
});

it('la migración conserva el arriendo existente como diario', function () {
    $camion = Camion::factory()->create(['arriendo_monto' => 100]);
    $migracion = require database_path('migrations/2026_11_28_170000_add_periodo_arriendo_to_camiones.php');

    $migracion->down();
    DB::table('camiones')->where('id', $camion->id)->update(['costo_arriendo_diario' => 95000]);
    DB::table('camion_arriendos')->where('camion_id', $camion->id)->update(['costo_diario' => 95000]);
    $migracion->up();

    expect($camion->fresh())->arriendo_monto->toBe(95000)->arriendo_periodo->toBe('dia')
        ->and($camion->arriendos()->sole())->monto->toBe(95000)->periodo->toBe('dia');
});
