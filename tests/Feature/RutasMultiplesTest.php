<?php

use App\Models\Administrador;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use App\Services\Rutas\RepartidorDePuntos;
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

    return ['chofer_id' => $chofer->id, 'camion_id' => $camion->id];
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

it('reparte por zonas compactas, prioriza los llenos y deja el excedente sin ruta', function () {
    dosZonas();
    $lleno = Punto::factory()->lleno()->create(['latitud' => -38.7105, 'longitud' => -72.60]);

    $reparto = app(RepartidorDePuntos::class)->repartir(Punto::all(), 2, 4);
    expect(collect($reparto['grupos'])->flatten())->toHaveCount(8)->and($reparto['sin_asignar'])->toHaveCount(1);

    // Con cupo holgado cada chofer se queda en su zona.
    $reparto = app(RepartidorDePuntos::class)->repartir(Punto::all(), 2, 5);

    expect($reparto['sin_asignar'])->toBeEmpty()
        ->and(collect($reparto['grupos'])->flatten()->pluck('id'))->toContain($lleno->id);
    foreach ($reparto['grupos'] as $grupo) {
        $latitudes = collect($grupo)->map(fn (Punto $p): float => (float) $p->latitud);
        expect(count($grupo))->toBeGreaterThanOrEqual(3)->toBeLessThanOrEqual(5)
            ->and($latitudes->max() - $latitudes->min())->toBeLessThan(0.02);
    }
});

it('previsualiza sin crear nada y crea una ruta por chofer al confirmar', function () {
    dosZonas();
    $asignaciones = [pareja(), pareja()];

    $vista = $this->postJson('/api/v1/rutas/multiples/previsualizar', [
        'fecha_programada' => '2026-11-28', 'max_puntos' => 3, 'asignaciones' => $asignaciones,
    ])->assertOk()->assertJsonCount(2, 'data.rutas')->assertJsonCount(2, 'data.sin_asignar')->json('data.rutas');
    expect(Ruta::count())->toBe(0);

    $this->postJson('/api/v1/rutas/multiples', [
        'fecha_programada' => '2026-11-28',
        'rutas' => array_map(fn (array $r): array => [
            'chofer_id' => $r['chofer_id'], 'camion_id' => $r['camion_id'], 'punto_ids' => array_column($r['puntos'], 'id'),
        ], $vista),
    ])->assertCreated()->assertJsonCount(2, 'data');

    expect(Ruta::count())->toBe(2)
        ->and(RutaPunto::count())->toBe(6)
        ->and(RutaPunto::distinct()->count('punto_id'))->toBe(6)
        ->and((int) Ruta::sum('puntos_excluidos_count'))->toBe(0);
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
    $this->postJson('/api/v1/rutas/multiples/previsualizar', ['fecha_programada' => '2026-11-27', 'max_puntos' => 5, 'asignaciones' => [$pareja]])->assertUnprocessable();
    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-27', 'rutas' => [[...$pareja, 'punto_ids' => [1]]]])->assertUnprocessable();
});

it('mantiene las reglas de parejas y de rutas activas', function () {
    Punto::factory()->count(2)->create();
    $una = pareja();
    $otra = pareja();

    $this->postJson('/api/v1/rutas/multiples/previsualizar', [
        'fecha_programada' => '2026-11-28', 'max_puntos' => 5,
        'asignaciones' => [['chofer_id' => $una['chofer_id'], 'camion_id' => $otra['camion_id']]],
    ])->assertUnprocessable();

    $this->postJson('/api/v1/rutas/generar', [...$una, 'fecha_programada' => '2026-11-28'])->assertCreated();
    $this->postJson('/api/v1/rutas/multiples/previsualizar', [
        'fecha_programada' => '2026-11-29', 'max_puntos' => 5, 'asignaciones' => [$una],
    ])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create(['role' => 'chofer']));
    $this->postJson('/api/v1/rutas/multiples', [])->assertForbidden();
});
