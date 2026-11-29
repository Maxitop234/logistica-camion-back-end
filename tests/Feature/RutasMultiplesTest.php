<?php

use App\Models\Administrador;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo('2026-11-28 12:00:00');
    // Sin OSRM: se usa el respaldo local.
    Http::fake(['*' => Http::response([], 500)]);
    $user = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user);
});

/** @return array{chofer_id: int, camion_id: int} */
function pareja(): array
{
    $chofer = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $chofer->id]);

    return ['chofer_id' => $chofer->id, 'camion_id' => $camion->id, 'origen' => ['tipo' => 'manual', 'latitud' => -38.7655, 'longitud' => -72.5865]];
}

/** Dos zonas separadas: cuatro puntos al norte y cuatro al sur. */
function dosZonas(): void
{
    foreach ([-38.71, -38.77] as $latitud) {
        for ($i = 0; $i < 4; $i++) {
            Punto::factory()->create(['latitud' => $latitud - $i * 0.001, 'longitud' => -72.60]);
        }
    }
}

function rutaCon(Punto $punto, string $fecha = '2026-11-28', string $estado = Ruta::ESTADO_PLANIFICADA): Ruta
{
    ['chofer_id' => $chofer, 'camion_id' => $camion] = pareja();
    $ruta = Ruta::create(['chofer_id' => $chofer, 'camion_id' => $camion, 'fecha_programada' => $fecha, 'estado' => $estado]);
    $ruta->paradas()->create(['punto_id' => $punto->id, 'orden_parada' => 1, 'estado_llenado_inicial' => 'alto', 'estado_parada' => RutaPunto::ESTADO_PENDIENTE]);

    return $ruta;
}

it('informa cuántos puntos hay y cuáles se pueden repartir en la fecha', function () {
    [$tomado] = Punto::factory()->lleno()->count(2)->create()->all();
    Punto::factory()->create(['estado_llenado' => 'alto', 'porcentaje_llenado' => 80]);
    Punto::factory()->create(['estado_llenado' => 'medio', 'porcentaje_llenado' => 50]);
    rutaCon($tomado);

    $this->getJson('/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-28')
        ->assertOk()
        ->assertJsonPath('data.activos', 4)
        ->assertJsonPath('data.lleno', 2)
        ->assertJsonPath('data.alto', 1)
        ->assertJsonPath('data.en_otra_ruta', 1)
        ->assertJsonCount(2, 'data.puntos');
});

it('previsualiza sin crear nada y crea una ruta por chofer al confirmar', function () {
    dosZonas();
    $puntos = Punto::orderBy('id')->pluck('id');
    $solicitud = [
        'fecha_programada' => '2026-11-28',
        'rutas' => [
            [...pareja(), 'punto_ids' => $puntos->take(4)->values()->all()],
            [...pareja(), 'punto_ids' => $puntos->skip(4)->values()->all()],
        ],
    ];

    $vista = $this->postJson('/api/v1/rutas/multiples/previsualizar', $solicitud)
        ->assertOk()->assertJsonCount(2, 'data.rutas')->json('data.rutas');
    expect(Ruta::count())->toBe(0)
        ->and($vista[0]['punto_ids'])->toHaveCount(4)
        ->and($vista[0]['distancia_km'])->toBeGreaterThan(0)
        ->and($vista[0]['duracion_min'])->toBeGreaterThan(0)
        ->and($vista[0]['encoded_polyline'])->not->toBeEmpty();

    $this->postJson('/api/v1/rutas/multiples', $solicitud)->assertCreated()->assertJsonCount(2, 'data');

    expect(Ruta::count())->toBe(2)
        ->and(RutaPunto::distinct()->count('punto_id'))->toBe(8)
        ->and((int) Ruta::sum('puntos_excluidos_count'))->toBe(0);
});

it('al confirmar rechaza un punto que ya tomó otra ruta o que dejó de estar listo', function () {
    [$tomado, $bajado, $libre] = Punto::factory()->count(3)->create()->all();
    rutaCon($tomado);
    $bajado->update(['estado_llenado' => 'bajo', 'porcentaje_llenado' => 20]);

    foreach ([$tomado, $bajado] as $punto) {
        $this->postJson('/api/v1/rutas/multiples', [
            'fecha_programada' => '2026-11-28',
            'rutas' => [[...pareja(), 'punto_ids' => [$libre->id]], [...pareja(), 'punto_ids' => [$punto->id]]],
        ])->assertStatus(409)
            ->assertJsonPath('message', fn (string $m): bool => str_contains($m, $punto->nombre));
    }

    expect(RutaPunto::where('punto_id', $libre->id)->exists())->toBeFalse();
});

it('rechaza un camión de otro chofer y admite un chofer y un camión libres', function () {
    $punto = Punto::factory()->create();
    $chofer = Chofer::factory()->create();
    $solicitud = fn (int $camion): array => [
        'fecha_programada' => '2026-11-28',
        'rutas' => [['chofer_id' => $chofer->id, 'camion_id' => $camion, 'punto_ids' => [$punto->id]]],
    ];

    $this->postJson('/api/v1/rutas/multiples', $solicitud(pareja()['camion_id']))->assertUnprocessable();
    expect(Ruta::count())->toBe(0);

    $this->postJson('/api/v1/rutas/multiples', $solicitud(Camion::factory()->create(['chofer_actual_id' => null])->id))
        ->assertCreated();
});

it('rechaza el mismo punto en dos rutas de una misma solicitud', function () {
    $punto = Punto::factory()->create();

    $this->postJson('/api/v1/rutas/multiples', [
        'fecha_programada' => '2026-11-28',
        'rutas' => [[...pareja(), 'punto_ids' => [$punto->id]], [...pareja(), 'punto_ids' => [$punto->id]]],
    ])->assertUnprocessable();

    expect(Ruta::count())->toBe(0);
});

it('excluye de la generación individual y múltiple los puntos ya en ruta ese día', function () {
    [$tomado, $libre] = Punto::factory()->count(2)->create()->all();
    rutaCon($tomado);

    $this->postJson('/api/v1/rutas/generar', [...pareja(), 'fecha_programada' => '2026-11-28'])
        ->assertCreated()
        ->assertJsonCount(1, 'data.paradas');
    expect(RutaPunto::where('punto_id', $tomado->id)->count())->toBe(1);

    // Ya no quedan puntos libres: ni la individual ni la múltiple pueden repetirlos.
    $this->postJson('/api/v1/rutas/generar', [...pareja(), 'fecha_programada' => '2026-11-28'])->assertUnprocessable();
    $this->postJson('/api/v1/rutas/multiples', [
        'fecha_programada' => '2026-11-28',
        'rutas' => [[...pareja(), 'punto_ids' => [$libre->id]]],
    ])->assertStatus(409);
});

it('una solicitud simultánea que toma el mismo punto hace fallar a la otra', function () {
    $punto = Punto::factory()->create();
    $competidora = false;
    // Mientras la primera solicitud espera a OSRM, otra crea una ruta con el mismo punto.
    Http::swap(new Factory);
    Http::fake(function () use ($punto, &$competidora) {
        if (! $competidora) {
            $competidora = true;
            rutaCon($punto);
        }

        return Http::response([], 500);
    });

    $this->postJson('/api/v1/rutas/generar', [...pareja(), 'fecha_programada' => '2026-11-28'])->assertStatus(409);

    expect($competidora)->toBeTrue()
        ->and(RutaPunto::where('punto_id', $punto->id)->count())->toBe(1)
        ->and(Ruta::count())->toBe(1);
});

it('la base de datos impide el mismo punto en dos rutas activas del día', function () {
    $punto = Punto::factory()->create();
    $primera = rutaCon($punto);

    expect(fn () => DB::transaction(fn () => rutaCon($punto)))->toThrow(UniqueConstraintViolationException::class);

    // Otra fecha, o una ruta que ya no está activa, sí se permite.
    rutaCon($punto, '2026-11-29');
    $primera->update(['estado' => Ruta::ESTADO_CANCELADA]);
    rutaCon($punto);

    expect(RutaPunto::where('punto_id', $punto->id)->count())->toBe(3);
});

it('no permite fechas pasadas', function () {
    Punto::factory()->create();
    $pareja = pareja();

    $this->postJson('/api/v1/rutas/generar', [...$pareja, 'fecha_programada' => '2026-11-27'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.fecha_programada.0', 'La fecha de la ruta no puede ser pasada.');
    $this->getJson('/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-27')->assertUnprocessable();
    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-27', 'rutas' => [[...$pareja, 'punto_ids' => [1]]]])->assertUnprocessable();
});

it('mantiene las reglas de parejas y de rutas activas', function () {
    $punto = Punto::factory()->count(2)->create()->last();
    $una = pareja();
    $otra = pareja();

    $this->postJson('/api/v1/rutas/multiples/previsualizar', [
        'fecha_programada' => '2026-11-28',
        'rutas' => [['chofer_id' => $una['chofer_id'], 'camion_id' => $otra['camion_id'], 'punto_ids' => [$punto->id]]],
    ])->assertUnprocessable();

    $this->postJson('/api/v1/rutas/generar', [...$una, 'fecha_programada' => '2026-11-28'])->assertCreated();
    $this->postJson('/api/v1/rutas/multiples/previsualizar', [
        'fecha_programada' => '2026-11-29', 'rutas' => [[...$una, 'punto_ids' => [$punto->id]]],
    ])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create(['role' => 'chofer']));
    $this->getJson('/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-28')->assertForbidden();
    $this->postJson('/api/v1/rutas/multiples', [])->assertForbidden();
});
