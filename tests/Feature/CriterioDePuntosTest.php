<?php

use App\Models\Administrador;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\TelemetriaGps;
use App\Models\User;
use App\Services\Rutas\SeleccionDePuntos;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo('2026-11-30 12:00:00');
    Http::fake(['*' => Http::response([], 500)]);
    $user = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user);
});

/** Punto a lo largo de un meridiano: mientras menor la latitud, más al sur. */
function puntoEn(float $latitud, string $estado = 'alto', int $porcentaje = 80): Punto
{
    return Punto::factory()->create([
        'latitud' => $latitud,
        'longitud' => -72.6,
        'estado_llenado' => $estado,
        'porcentaje_llenado' => $porcentaje,
        'ultima_actualizacion_estado' => '2026-11-30 08:00:00',
    ]);
}

/** @return array<string, mixed> */
function parejaEn(?float $origen = null): array
{
    $chofer = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $chofer->id]);

    return [
        'chofer_id' => $chofer->id,
        'camion_id' => $camion->id,
        ...$origen === null ? [] : ['origen' => ['tipo' => 'manual', 'latitud' => $origen, 'longitud' => -72.6]],
    ];
}

/** @param array<string, mixed> $pareja */
function posicionDe(array $pareja, float $latitud, int $haceMinutos): void
{
    $ruta = Ruta::create(['chofer_id' => $pareja['chofer_id'], 'camion_id' => $pareja['camion_id'], 'fecha_programada' => '2026-11-29', 'estado' => Ruta::ESTADO_COMPLETADA]);
    TelemetriaGps::create([
        'ruta_id' => $ruta->id,
        'chofer_id' => $pareja['chofer_id'],
        'camion_id' => $pareja['camion_id'],
        'ping_uuid' => (string) Str::uuid(),
        'latitud' => $latitud,
        'longitud' => -72.6,
        'velocidad_kmh' => 0,
        'capturado_en' => now()->subMinutes($haceMinutos),
    ]);
}

/** @return list<int> */
function puntosDeLaRutaNueva(int $choferId): array
{
    return RutaPunto::whereHas('ruta', fn ($q) => $q->where('chofer_id', $choferId)->where('fecha_programada', '2026-11-30'))
        ->pluck('punto_id')->sort()->values()->all();
}

function generarCon(array $datos)
{
    return test()->postJson('/api/v1/rutas/generar', ['fecha_programada' => '2026-11-30', ...$datos]);
}

it('elige los más cercanos al origen del mapa y desempata por llenado', function () {
    $lejosLleno = puntoEn(-38.79, 'lleno', 99);
    $cerca = puntoEn(-38.701);
    $empateAlto = puntoEn(-38.71);
    $empateLleno = puntoEn(-38.71, 'lleno', 95);
    $pareja = parejaEn(-38.70);

    generarCon([...$pareja, 'criterio' => 'cercanos', 'cantidad' => 2])->assertCreated();

    expect(puntosDeLaRutaNueva($pareja['chofer_id']))->toBe([$cerca->id, $empateLleno->id]);
});

it('usa el GPS reciente y, sin él, la última posición conocida', function (int $haceMinutos, string $estado) {
    $norte = puntoEn(-38.70);
    $sur = puntoEn(-38.78, 'lleno', 99);
    $pareja = parejaEn();
    posicionDe($pareja, -38.701, $haceMinutos);

    generarCon([...$pareja, 'criterio' => 'cercanos', 'cantidad' => 1])
        ->assertCreated()
        ->assertJsonPath('data.estado', $estado);

    expect(puntosDeLaRutaNueva($pareja['chofer_id']))->toBe([$norte->id]);
})->with([
    'GPS reciente' => [2, Ruta::ESTADO_PLANIFICADA],
    'posición antigua: el orden espera al GPS' => [3000, Ruta::ESTADO_PENDIENTE_UBICACION],
]);

it('rechaza la cercanía si el chofer nunca tuvo posición', function () {
    puntoEn(-38.70);

    generarCon([...parejaEn(), 'criterio' => 'cercanos', 'cantidad' => 1])
        ->assertUnprocessable()
        ->assertJsonPath('message', SeleccionDePuntos::SIN_REFERENCIA);

    expect(Ruta::count())->toBe(0);
});

it('reparte por turnos respetando la cantidad de cada chofer', function (array $cantidades, array $esperado) {
    // De norte a sur: p0 … p6.
    $puntos = array_map(fn (int $i): int => puntoEn(-38.70 - $i * 0.01)->id, range(0, 6));
    $origenes = [-38.699, -38.761, -38.729];
    $rutas = [];
    foreach ($cantidades as $i => $cantidad) {
        $rutas[] = [...parejaEn($origenes[$i]), 'criterio' => 'cercanos', 'cantidad' => $cantidad];
    }

    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-30', 'rutas' => $rutas])->assertCreated();

    foreach ($rutas as $i => $ruta) {
        expect(puntosDeLaRutaNueva($ruta['chofer_id']))->toBe(array_map(fn (int $n): int => $puntos[$n], $esperado[$i]));
    }
})->with([
    'dos choferes' => [[3, 1], [[0, 1, 2], [6]]],
    'tres choferes' => [[3, 2, 1], [[0, 1, 2], [5, 6], [3]]],
]);

it('usa tal cual la lista elegida a mano y reparte lo demás por criterio', function () {
    $lleno = puntoEn(-38.70, 'lleno', 99);
    $alto = puntoEn(-38.71, 'alto', 75);
    $otro = puntoEn(-38.72, 'alto', 85);
    $manual = [...parejaEn(-38.70), 'manual' => true, 'punto_ids' => [$alto->id]];
    $auto = [...parejaEn(-38.70), 'cantidad' => 1];

    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-30', 'rutas' => [$manual, $auto]])->assertCreated();

    expect(puntosDeLaRutaNueva($manual['chofer_id']))->toBe([$alto->id])
        ->and(puntosDeLaRutaNueva($auto['chofer_id']))->toBe([$lleno->id]);

    $unica = parejaEn(-38.70);
    generarCon([...$unica, 'manual' => true, 'punto_ids' => [$otro->id]])->assertCreated();
    expect(puntosDeLaRutaNueva($unica['chofer_id']))->toBe([$otro->id]);

    generarCon([...parejaEn(-38.70), 'manual' => true])->assertUnprocessable();
});

it('rechaza la vista que ya no coincide con el criterio', function () {
    $cerca = puntoEn(-38.701);
    $lejos = puntoEn(-38.75);

    generarCon([...parejaEn(-38.70), 'criterio' => 'cercanos', 'cantidad' => 1, 'punto_ids' => [$lejos->id]])
        ->assertStatus(409)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Cambiaron los puntos más cercanos'));
    expect(Ruta::count())->toBe(0);

    generarCon([...parejaEn(-38.70), 'criterio' => 'cercanos', 'cantidad' => 1, 'punto_ids' => [$cerca->id]])->assertCreated();
});

it('revalida los puntos que otra ruta tomó, también dentro de la transacción', function () {
    $tomado = puntoEn(-38.70);
    $libre = puntoEn(-38.71);
    generarCon([...parejaEn(-38.70), 'manual' => true, 'punto_ids' => [$tomado->id]])->assertCreated();

    generarCon([...parejaEn(-38.70), 'manual' => true, 'punto_ids' => [$tomado->id]])
        ->assertStatus(409)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, $tomado->nombre));

    // Mientras se espera a OSRM el punto elegido a mano se desactiva.
    Http::swap(new Factory);
    Http::fake(function () use ($libre) {
        $libre->update(['activo' => false]);

        return Http::response([], 500);
    });
    generarCon([...parejaEn(-38.70), 'manual' => true, 'punto_ids' => [$libre->id]])->assertStatus(409);

    expect(Ruta::count())->toBe(1);
});

it('previsualiza una ruta con un camión sin chofer asignado', function () {
    $punto = puntoEn(-38.70);
    $pareja = parejaEn(-38.72);
    Camion::whereKey($pareja['camion_id'])->update(['chofer_actual_id' => null]);

    $this->postJson('/api/v1/rutas/multiples/previsualizar', [
        'fecha_programada' => '2026-11-30',
        'rutas' => [[...$pareja, 'manual' => true, 'punto_ids' => [$punto->id]]],
    ])->assertOk()->assertJsonPath('data.rutas.0.punto_ids', [$punto->id]);

    expect(Ruta::count())->toBe(0);
});

it('informa las últimas posiciones y por qué un punto no se puede agregar', function () {
    $listo = puntoEn(-38.70);
    $medio = puntoEn(-38.71, 'medio', 50);
    $inactivo = puntoEn(-38.72);
    $inactivo->update(['activo' => false]);
    $tomado = puntoEn(-38.73);
    generarCon([...parejaEn(-38.70), 'manual' => true, 'punto_ids' => [$tomado->id]])->assertCreated();
    $pareja = parejaEn();
    posicionDe($pareja, -38.75, 3000);

    $data = $this->getJson('/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-30')->assertOk()->json('data');

    expect(array_column($data['puntos'], 'id'))->toBe([$listo->id])
        ->and(array_column($data['no_disponibles'], 'motivo', 'id'))->toBe([
            $medio->id => 'Nivel menor a Alto',
            $inactivo->id => 'Punto desactivado',
            $tomado->id => 'Ya está en otra ruta de esa fecha',
        ])
        ->and($data['origenes_gps'])->toBe([])
        ->and($data['ultimas_posiciones'][0]['chofer_id'])->toBe($pareja['chofer_id']);
});
