<?php

use App\Models\Administrador;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use App\Services\Rutas\CreadorDeRutas;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo('2026-11-29 12:00:00');
    Http::fake(['*' => Http::response([], 500)]);
    $user = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user);
});

function puntoCon(string $estado, int $porcentaje, string $lectura = '2026-11-29 08:00:00'): Punto
{
    return Punto::factory()->create([
        'estado_llenado' => $estado,
        'porcentaje_llenado' => $porcentaje,
        'ultima_actualizacion_estado' => $lectura,
    ]);
}

/** @return array<string, mixed> */
function pedidoDeRuta(bool $conOrigen = true): array
{
    $chofer = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $chofer->id]);

    return [
        'chofer_id' => $chofer->id,
        'camion_id' => $camion->id,
        ...$conOrigen ? ['origen' => ['tipo' => 'manual', 'latitud' => -38.7655, 'longitud' => -72.5865]] : [],
    ];
}

it('ordena Lleno antes que Alto, por porcentaje y en empate la lectura más antigua', function () {
    $alto = puntoCon('alto', 89);
    $llenoBajo = puntoCon('lleno', 90);
    $llenoReciente = puntoCon('lleno', 98, '2026-11-29 09:00:00');
    $llenoAntiguo = puntoCon('lleno', 98, '2026-11-28 09:00:00');

    expect(CreadorDeRutas::masLlenos(Punto::orderBy('id')->get(), 4)->pluck('id')->all())
        ->toBe([$llenoAntiguo->id, $llenoReciente->id, $llenoBajo->id, $alto->id]);
});

it('genera la ruta con la cantidad pedida, de 1 hasta el total', function () {
    $alto = puntoCon('alto', 80);
    $lleno = puntoCon('lleno', 95);

    $this->postJson('/api/v1/rutas/generar', [...pedidoDeRuta(), 'fecha_programada' => '2026-11-29', 'cantidad' => 1])
        ->assertCreated()
        ->assertJsonCount(1, 'data.paradas')
        ->assertJsonPath('data.paradas.0.punto.id', $lleno->id);

    $this->postJson('/api/v1/rutas/generar', [...pedidoDeRuta(), 'fecha_programada' => '2026-11-30', 'cantidad' => 2])
        ->assertCreated()
        ->assertJsonCount(2, 'data.paradas');

    expect(RutaPunto::where('punto_id', $alto->id)->count())->toBe(1);
});

it('rechaza cantidades no válidas o mayores que lo disponible', function () {
    puntoCon('lleno', 95);
    $pedido = [...pedidoDeRuta(), 'fecha_programada' => '2026-11-29'];

    foreach ([0, -1, 1.5, 'dos'] as $cantidad) {
        $this->postJson('/api/v1/rutas/generar', [...$pedido, 'cantidad' => $cantidad])
            ->assertUnprocessable()->assertJsonValidationErrors('cantidad');
    }
    $this->postJson('/api/v1/rutas/generar', [...$pedido, 'cantidad' => 2])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Solo queda 1 punto disponible para esa fecha. Revisa la cantidad.');

    expect(Ruta::count())->toBe(0);
});

it('sin posición del chofer reserva exactamente los puntos elegidos', function () {
    puntoCon('alto', 75);
    $llenos = [puntoCon('lleno', 99)->id, puntoCon('lleno', 91)->id];

    $this->postJson('/api/v1/rutas/generar', [...pedidoDeRuta(conOrigen: false), 'fecha_programada' => '2026-11-29', 'cantidad' => 2])
        ->assertCreated()
        ->assertJsonPath('data.estado', Ruta::ESTADO_PENDIENTE_UBICACION);

    expect(RutaPunto::pluck('punto_id')->sort()->values()->all())->toBe($llenos);
});

it('en varias rutas exige que se envíen los puntos más llenos y la cantidad correcta', function () {
    $alto = puntoCon('alto', 80);
    $lleno = puntoCon('lleno', 95);
    $otro = puntoCon('lleno', 92);
    $uno = pedidoDeRuta();
    $dos = pedidoDeRuta();
    $crear = fn (array $rutas) => $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-29', 'rutas' => $rutas]);

    $crear([[...$uno, 'cantidad' => 1, 'punto_ids' => [$lleno->id]], [...$dos, 'cantidad' => 1, 'punto_ids' => [$alto->id]]])
        ->assertStatus(409)
        ->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'Cambiaron los puntos más llenos'));
    $crear([[...$uno, 'cantidad' => 2, 'punto_ids' => [$lleno->id]]])->assertUnprocessable();
    $crear([[...$uno, 'cantidad' => 1, 'punto_ids' => [$lleno->id]], [...$dos, 'punto_ids' => [$otro->id]]])->assertUnprocessable();
    expect(Ruta::count())->toBe(0);

    // Lo que queda sin asignar no impide crear.
    $crear([[...$uno, 'cantidad' => 1, 'punto_ids' => [$otro->id]], [...$dos, 'cantidad' => 1, 'punto_ids' => [$lleno->id]]])
        ->assertCreated()->assertJsonCount(2, 'data');
});

it('revalida los más llenos dentro de la transacción', function () {
    puntoCon('lleno', 91);
    $cambiado = false;
    // Mientras se espera a OSRM aparece un punto más lleno que el elegido.
    Http::swap(new Factory);
    Http::fake(function () use (&$cambiado) {
        if (! $cambiado) {
            $cambiado = true;
            puntoCon('lleno', 99);
        }

        return Http::response([], 500);
    });

    $this->postJson('/api/v1/rutas/generar', [...pedidoDeRuta(), 'fecha_programada' => '2026-11-29', 'cantidad' => 1])
        ->assertStatus(409);

    expect($cambiado)->toBeTrue()->and(Ruta::count())->toBe(0);
});

it('informa la fecha de la lectura de cada punto disponible', function () {
    puntoCon('lleno', 91, '2026-11-29 08:00:00');

    $this->getJson('/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-29')
        ->assertOk()
        ->assertJsonPath('data.puntos.0.lectura_en', '2026-11-29T08:00:00+00:00');
});
