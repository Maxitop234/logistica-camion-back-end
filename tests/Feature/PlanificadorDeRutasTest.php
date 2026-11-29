<?php

use App\Models\Administrador;
use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\NotificacionChofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\User;
use App\Services\OsmRouteOptimizerService;
use App\Services\Rutas\ActivadorDeRutaPendiente;
use App\Services\Rutas\Extremo;
use App\Services\Rutas\SelectorDePuntos;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->travelTo('2026-11-29 12:00:00');
    // Sin OSRM: se usa el respaldo local.
    Http::fake(['*' => Http::response([], 500)]);
    $this->admin = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $this->admin->id]);
    Sanctum::actingAs($this->admin);
    $this->chofer = Chofer::factory()->create();
    $this->camion = Camion::factory()->create(['chofer_actual_id' => $this->chofer->id]);
});

/** @return array<string, Punto> */
function puntosEnFila(string ...$llenos): array
{
    $puntos = [];
    foreach ([
        'A' => [-38.701, -72.600],
        'B' => [-38.705, -72.600],
        'C' => [-38.740, -72.600],
        'D' => [-38.790, -72.600],
        'E' => [-38.788, -72.600],
        'F' => [-38.730, -72.660],
    ] as $nombre => [$latitud, $longitud]) {
        $lleno = in_array($nombre, $llenos, true);
        $puntos[$nombre] = Punto::factory()->create([
            'nombre' => $nombre, 'latitud' => $latitud, 'longitud' => $longitud,
            'estado_llenado' => $lleno ? 'lleno' : 'alto', 'porcentaje_llenado' => $lleno ? 95 : 80,
        ]);
    }

    return $puntos;
}

/** @return list<string> */
function elegidos(string $criterio, int $cantidad, bool $priorizarLleno = false): array
{
    return SelectorDePuntos::elegir(
        Punto::orderBy('id')->get(),
        $criterio,
        $cantidad,
        $priorizarLleno,
        Extremo::manual(-38.70, -72.60),
        Extremo::manual(-38.76, -72.60),
    )->pluck('nombre')->all();
}

/** @return array<string, mixed> */
function planAutomatico(object $t, int $cantidad = 2): array
{
    return [
        'fecha_programada' => '2026-11-29',
        'rutas' => [[
            'chofer_id' => $t->chofer->id,
            'camion_id' => $t->camion->id,
            'seleccion' => ['criterio' => 'cercanos', 'cantidad' => $cantidad, 'priorizar_lleno' => false],
        ]],
    ];
}

function rutaAutomatica(object $t, int $cantidad = 2): Ruta
{
    $id = $t->postJson('/api/v1/rutas/multiples', planAutomatico($t, $cantidad))
        ->assertCreated()
        ->assertJsonPath('data.0.estado', Ruta::ESTADO_PENDIENTE_UBICACION)
        ->assertJsonPath('data.0.seleccion.cantidad', $cantidad)
        ->json('data.0.id');

    return Ruta::findOrFail($id);
}

/** @return array<string, mixed> */
function primerPing(array $cambios = []): array
{
    return [
        'ping_uuid' => (string) Str::uuid(),
        'latitud' => -38.700,
        'longitud' => -72.600,
        'precision_m' => 8,
        'capturado_en' => now()->toIso8601String(),
        ...$cambios,
    ];
}

it('elige los más cercanos al origen', function () {
    puntosEnFila();

    expect(elegidos('cercanos', 3))->toBe(['A', 'B', 'C']);
});

it('en la zona más lejana toma el punto más lejano y sus vecinos', function () {
    puntosEnFila();

    expect(elegidos('zona_lejana', 3))->toBe(['D', 'E', 'C']);
});

it('en el camino toma los de menor desvío entre origen y destino', function () {
    puntosEnFila();

    expect(elegidos('en_camino', 3))->toEqualCanonicalizing(['A', 'B', 'C']);
});

it('puede priorizar los puntos llenos dentro del criterio', function () {
    puntosEnFila('C', 'D');

    expect(elegidos('cercanos', 3, true))->toBe(['C', 'D', 'A'])
        ->and(elegidos('cercanos', 3))->toBe(['A', 'B', 'C']);
});

it('la ruta automática sin GPS no reserva puntos y los elige una sola vez al llegar la posición', function () {
    $p = puntosEnFila();
    $ruta = rutaAutomatica($this);
    expect($ruta->paradas()->count())->toBe(0)
        ->and($p['A']->paradaActiva()->exists())->toBeFalse();

    // Mientras la primera posición espera a OSRM, llega otra.
    $competidora = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$competidora) {
        if ($competidora === null) {
            $competidora = false;
            $competidora = app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [primerPing(['latitud' => -38.79])]);
        }

        return Http::response([], 500);
    });
    app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [primerPing()]);
    app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [primerPing()]);

    $ruta->refresh();
    expect($ruta->estado)->toBe(Ruta::ESTADO_PLANIFICADA)
        ->and($ruta->paradas->pluck('punto_id')->all())->toEqualCanonicalizing([$p['A']->id, $p['B']->id])
        ->and($ruta->puntos_incluidos_count)->toBe(2)
        ->and($ruta->aviso_seleccion)->toBeNull()
        ->and($ruta->paradas()->whereNotNull('fecha_activa')->count())->toBe(2)
        ->and(AuditLog::where('accion', 'ruta_puntos_elegidos')->count())->toBe(1)
        ->and(AuditLog::where('accion', 'ruta_calculada')->count())->toBe(1)
        ->and(NotificacionChofer::count())->toBe(1);
});

it('al llegar el GPS no toma puntos de otra ruta y avisa si hay menos de los pedidos', function () {
    $p = puntosEnFila();
    $ruta = rutaAutomatica($this, 6);

    $otro = Chofer::factory()->create();
    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-29', 'rutas' => [[
        'chofer_id' => $otro->id,
        'camion_id' => Camion::factory()->create(['chofer_actual_id' => $otro->id])->id,
        'punto_ids' => [$p['A']->id],
        'origen' => ['tipo' => 'manual', 'latitud' => -38.70, 'longitud' => -72.60],
    ]]])->assertCreated();

    $this->actingAs($this->chofer->user, 'sanctum')->postJson('/api/v1/gps/ping', primerPing())
        ->assertCreated()->assertJsonPath('data.ruta_generada', $ruta->id);

    $ruta->refresh();
    expect($ruta->paradas->pluck('punto_id'))->toHaveCount(5)->not->toContain($p['A']->id)
        ->and($ruta->aviso_seleccion)->toBe('Se pidieron 6 puntos; disponibles: 5.');
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/rutas/avisos')
        ->assertOk()->assertJsonPath('data.0.aviso_seleccion', $ruta->aviso_seleccion);
});

it('sin puntos disponibles queda sin paradas y avisa; el administrador puede reintentar', function () {
    $ruta = rutaAutomatica($this);

    app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [primerPing()]);
    $ruta->refresh();
    expect($ruta->estado)->toBe(Ruta::ESTADO_PENDIENTE_UBICACION)
        ->and($ruta->paradas()->count())->toBe(0)
        ->and($ruta->aviso_seleccion)->toContain('quedó sin paradas')
        ->and(NotificacionChofer::count())->toBe(0);

    // Otra posición no vuelve a elegir; el origen manual sí.
    $punto = Punto::factory()->lleno()->create();
    expect(app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [primerPing()]))->toBeNull()
        ->and($ruta->paradas()->count())->toBe(0);
    $this->postJson("/api/v1/rutas/{$ruta->id}/origen", ['latitud' => -38.70, 'longitud' => -72.60])
        ->assertOk()
        ->assertJsonPath('data.estado', Ruta::ESTADO_PLANIFICADA)
        ->assertJsonPath('data.paradas.0.punto.id', $punto->id)
        ->assertJsonPath('data.aviso_seleccion', 'Se pidieron 2 puntos; disponibles: 1.');
});

it('con selección manual y sin GPS los puntos quedan reservados y solo espera el orden', function () {
    $p = puntosEnFila();
    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-29', 'rutas' => [[
        'chofer_id' => $this->chofer->id, 'camion_id' => $this->camion->id,
        'punto_ids' => [$p['D']->id, $p['F']->id],
    ]]])->assertCreated()
        ->assertJsonPath('data.0.estado', Ruta::ESTADO_PENDIENTE_UBICACION)
        ->assertJsonPath('data.0.seleccion', null);

    expect($p['D']->paradaActiva()->exists())->toBeTrue();
    app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [primerPing()]);
    expect(RutaPunto::pluck('punto_id')->all())->toEqualCanonicalizing([$p['D']->id, $p['F']->id])
        ->and(Ruta::first()->estado)->toBe(Ruta::ESTADO_PLANIFICADA);
});

it('rechaza con la lista de todo lo que cambió desde la vista previa', function () {
    $p = puntosEnFila();
    $otro = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $otro->id]);
    $origen = ['tipo' => 'manual', 'latitud' => -38.70, 'longitud' => -72.60];
    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-29', 'rutas' => [[
        'chofer_id' => $otro->id, 'camion_id' => $camion->id, 'punto_ids' => [$p['A']->id], 'origen' => $origen,
    ]]])->assertCreated();
    $p['B']->update(['estado_llenado' => 'bajo', 'porcentaje_llenado' => 20]);

    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-29', 'rutas' => [
        ['chofer_id' => $this->chofer->id, 'camion_id' => $this->camion->id, 'punto_ids' => [$p['A']->id, $p['B']->id, $p['C']->id], 'origen' => $origen],
        ['chofer_id' => $otro->id, 'camion_id' => $camion->id, 'punto_ids' => [$p['D']->id], 'origen' => $origen],
    ]])->assertStatus(409)->assertJsonPath('message', fn (string $m): bool => str_contains($m, 'A (quedó en otra ruta de esa fecha)')
        && str_contains($m, 'B (ya no está en Alto o Lleno)')
        && str_contains($m, 'Este chofer ya tiene la ruta'));

    expect(Ruta::count())->toBe(1);
});

it('limita las paradas de una ruta al máximo compatible con OSRM', function () {
    $maximo = OsmRouteOptimizerService::MAX_PARADAS_POR_RUTA;
    $ids = Punto::factory()->lleno()->count($maximo + 1)->create()->pluck('id')->all();
    $ruta = ['chofer_id' => $this->chofer->id, 'camion_id' => $this->camion->id];

    expect($maximo)->toBe(98);
    $this->postJson('/api/v1/rutas/multiples', ['fecha_programada' => '2026-11-29', 'rutas' => [[...$ruta, 'punto_ids' => $ids]]])
        ->assertUnprocessable();
    $this->postJson('/api/v1/rutas/generar', [...$ruta, 'fecha_programada' => '2026-11-29'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Una ruta admite como máximo 98 paradas.');
    expect(Ruta::count())->toBe(0);
});

it('entrega las paradas sugeridas de los parámetros generales', function () {
    $url = '/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-29';
    $this->getJson($url)->assertOk()->assertJsonPath('data.paradas_sugeridas', 30)->assertJsonPath('data.max_paradas', 98);

    $this->putJson('/api/v1/kpis/parametros', ['paradas_sugeridas_por_ruta' => 12])->assertOk();
    $this->getJson($url)->assertJsonPath('data.paradas_sugeridas', 12);
});
