<?php

use App\Models\Administrador;
use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\NotificacionChofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\TelemetriaGps;
use App\Models\User;
use App\Services\OsmRouteOptimizerService;
use App\Services\Rutas\ActivadorDeRutaPendiente;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    Http::fake(['*' => Http::response([], 500)]);
    $this->admin = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $this->admin->id]);
    $this->chofer = Chofer::factory()->create();
    $this->camion = Camion::factory()->create(['chofer_actual_id' => $this->chofer->id]);
    $this->cerca = Punto::factory()->lleno()->create(['latitud' => -38.7180, 'longitud' => -72.6050]);
    $this->lejos = Punto::factory()->lleno()->create(['latitud' => -38.7500, 'longitud' => -72.5900]);
    $this->pedido = [
        'camion_id' => $this->camion->id,
        'chofer_id' => $this->chofer->id,
        'fecha_programada' => now()->addDay()->format('Y-m-d'),
    ];
});

function generarPendiente(object $t): Ruta
{
    $id = $t->actingAs($t->admin, 'sanctum')->postJson('/api/v1/rutas/generar', $t->pedido)
        ->assertCreated()
        ->assertJsonPath('data.estado', Ruta::ESTADO_PENDIENTE_UBICACION)
        ->json('data.id');

    return Ruta::findOrFail($id);
}

/** @return array<string, mixed> */
function posicion(array $cambios = []): array
{
    return [
        'ping_uuid' => (string) Str::uuid(),
        'latitud' => -38.7170,
        'longitud' => -72.6040,
        'precision_m' => 8,
        'capturado_en' => now()->toIso8601String(),
        ...$cambios,
    ];
}

it('termina el recorrido en el destino elegido y lo guarda', function () {
    $ruta = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/rutas/generar', [
        ...$this->pedido,
        'origen' => ['tipo' => 'manual', 'latitud' => -38.7170, 'longitud' => -72.6040],
        'destino' => ['tipo' => 'manual', 'latitud' => -38.7400, 'longitud' => -72.6200],
    ])
        ->assertCreated()
        ->assertJsonPath('data.origen.tipo', 'manual')
        ->assertJsonPath('data.destino.tipo', 'manual')
        ->assertJsonPath('data.destino.latitud', -38.74);

    $trazado = OsmRouteOptimizerService::decodificarPolilinea($ruta->json('data.encoded_polyline'));
    expect($trazado[0])->toBe([-38.717, -72.604])
        ->and(end($trazado))->toBe([-38.74, -72.62]);

    // Al iniciar se respetan el origen elegido a mano y el destino.
    $iniciada = $this->actingAs($this->chofer->user, 'sanctum')
        ->postJson("/api/v1/rutas/{$ruta->json('data.id')}/iniciar", ['latitud' => -38.76, 'longitud' => -72.58])
        ->assertOk()
        ->assertJsonPath('data.origen.latitud', -38.717)
        ->assertJsonPath('data.paradas.0.punto.id', $this->cerca->id);
    $trazado = OsmRouteOptimizerService::decodificarPolilinea($iniciada->json('data.encoded_polyline'));
    expect(end($trazado))->toBe([-38.74, -72.62]);
});

it('exige las coordenadas de un origen o destino manual', function () {
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/rutas/generar', [...$this->pedido, 'origen' => ['tipo' => 'manual'], 'destino' => ['tipo' => 'manual', 'latitud' => -38.7]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['origen.latitud', 'destino.longitud']);
});

it('sin posición reciente queda pendiente de ubicación con los puntos reservados', function () {
    $ruta = generarPendiente($this);

    expect((float) $ruta->distancia_estimada_km)->toBe(0.0)
        ->and($ruta->encoded_polyline)->toBeNull()
        ->and($ruta->paradas()->whereNotNull('fecha_activa')->count())->toBe(2)
        ->and($this->cerca->paradaActiva()->exists())->toBeTrue();

    // Otro chofer no puede tomar esos puntos y este no puede recibir otra ruta.
    $otro = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $otro->id]);
    $this->postJson('/api/v1/rutas/generar', [...$this->pedido, 'chofer_id' => $otro->id, 'camion_id' => $camion->id])
        ->assertUnprocessable();
    Punto::factory()->lleno()->create();
    $this->postJson('/api/v1/rutas/generar', $this->pedido)
        ->assertUnprocessable()
        ->assertJsonPath('message', "Este chofer ya tiene la ruta #{$ruta->id} pendiente de ubicación. Cancélala o finalízala antes de generar otra.");

    $this->actingAs($this->chofer->user, 'sanctum')->getJson('/api/v1/chofer/ruta-activa')
        ->assertOk()->assertJsonPath('data.estado', Ruta::ESTADO_PENDIENTE_UBICACION);
    $this->postJson("/api/v1/rutas/{$ruta->id}/iniciar")->assertUnprocessable();
});

it('calcula la ruta con la primera posición válida, aunque llegue tarde, sin guardarla como telemetría', function () {
    $ruta = generarPendiente($this);
    $capturada = now()->addMinutes(2);
    $this->travel(3)->hours();

    $this->actingAs($this->chofer->user, 'sanctum')->postJson('/api/v1/gps/ping', ['pings' => [
        posicion(['capturado_en' => $capturada->toIso8601String(), 'precision_m' => 500]),
        posicion(['capturado_en' => $capturada->toIso8601String(), 'ruta_id' => $ruta->id]),
        posicion(['latitud' => -38.76]),
    ]])->assertCreated()->assertJsonPath('data.ruta_generada', $ruta->id);

    $ruta->refresh();
    expect($ruta->estado)->toBe(Ruta::ESTADO_PLANIFICADA)
        ->and($ruta->origen_tipo)->toBe('gps')
        ->and($ruta->origen_latitud)->toBe(-38.717)
        ->and((float) $ruta->distancia_estimada_km)->toBeGreaterThan(0)
        ->and($ruta->encoded_polyline)->not->toBeEmpty()
        ->and($ruta->paradas->first()->punto_id)->toBe($this->cerca->id)
        ->and(TelemetriaGps::count())->toBe(0)
        ->and(NotificacionChofer::where('tipo', NotificacionChofer::TIPO_RUTA_GENERADA)->count())->toBe(1);

    $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/rutas/avisos')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ruta->id);
});

it('ignora posiciones imprecisas, anteriores a la ruta o simuladas fuera de la demo', function () {
    config(['app.demo_mode' => false]);
    $ruta = generarPendiente($this);
    $this->actingAs($this->chofer->user, 'sanctum');

    $this->postJson('/api/v1/gps/ping', posicion(['precision_m' => 200]))->assertStatus(409);
    $this->postJson('/api/v1/gps/ping', posicion(['capturado_en' => now()->subHour()->toIso8601String()]))->assertStatus(409);
    $this->postJson('/api/v1/gps/ping', posicion(['simulado' => true]))->assertForbidden();

    expect($ruta->refresh()->estado)->toBe(Ruta::ESTADO_PENDIENTE_UBICACION);
});

it('se calcula una sola vez aunque lleguen posiciones a la vez', function () {
    $ruta = generarPendiente($this);
    $competidora = null;
    // Mientras la primera posición espera a OSRM, otra calcula la misma ruta.
    Http::swap(new Factory);
    Http::fake(function () use (&$competidora) {
        if ($competidora === null) {
            $competidora = false;
            $competidora = app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [posicion(['latitud' => -38.73])]);
        }

        return Http::response([], 500);
    });

    $primera = app(ActivadorDeRutaPendiente::class)->conPings($this->chofer, [posicion()]);

    expect($competidora)->toBe($ruta->id)
        ->and($primera)->toBeNull()
        ->and($ruta->refresh()->origen_latitud)->toBe(-38.73)
        ->and(NotificacionChofer::count())->toBe(1)
        ->and(AuditLog::where('accion', 'ruta_calculada')->count())->toBe(1);
});

it('el administrador elige el origen de una ruta pendiente y se calcula al instante', function () {
    $ruta = generarPendiente($this);
    $origen = ['latitud' => -38.7170, 'longitud' => -72.6040];

    $this->actingAs($this->chofer->user, 'sanctum')->postJson("/api/v1/rutas/{$ruta->id}/origen", $origen)->assertForbidden();
    $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/rutas/{$ruta->id}/origen", $origen)
        ->assertOk()
        ->assertJsonPath('data.estado', Ruta::ESTADO_PLANIFICADA)
        ->assertJsonPath('data.origen.tipo', 'manual')
        ->assertJsonPath('data.activada_en', null);
    $this->postJson("/api/v1/rutas/{$ruta->id}/origen", $origen)->assertStatus(409);
});

it('cancelar una ruta pendiente libera sus puntos', function () {
    $ruta = generarPendiente($this);

    $this->postJson("/api/v1/rutas/{$ruta->id}/cancelar", ['motivo' => 'Sin chofer'])->assertOk();

    expect($ruta->paradas()->whereNotNull('fecha_activa')->count())->toBe(0);
    $this->postJson('/api/v1/rutas/generar', $this->pedido)->assertCreated();
});

it('en varias rutas previsualiza sin cifras la que espera el GPS y respeta origen y destino de cada una', function () {
    $otro = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $otro->id]);
    $solicitud = ['fecha_programada' => $this->pedido['fecha_programada'], 'rutas' => [
        ['chofer_id' => $this->chofer->id, 'camion_id' => $this->camion->id, 'punto_ids' => [$this->cerca->id]],
        [
            'chofer_id' => $otro->id, 'camion_id' => $camion->id, 'punto_ids' => [$this->lejos->id],
            'origen' => ['tipo' => 'manual', 'latitud' => -38.75, 'longitud' => -72.59],
            'destino' => ['tipo' => 'manual', 'latitud' => -38.74, 'longitud' => -72.62],
        ],
    ]];
    $this->actingAs($this->admin, 'sanctum');

    $this->postJson('/api/v1/rutas/multiples/previsualizar', $solicitud)
        ->assertOk()
        ->assertJsonPath('data.rutas.0.pendiente_ubicacion', true)
        ->assertJsonPath('data.rutas.0.distancia_km', null)
        ->assertJsonPath('data.rutas.1.pendiente_ubicacion', false);

    $this->postJson('/api/v1/rutas/multiples', $solicitud)
        ->assertCreated()
        ->assertJsonPath('data.0.estado', Ruta::ESTADO_PENDIENTE_UBICACION)
        ->assertJsonPath('data.1.estado', Ruta::ESTADO_PLANIFICADA)
        ->assertJsonPath('data.1.destino.latitud', -38.74);
});

it('lista juntas las rutas en todos sus estados', function () {
    $ruta = generarPendiente($this);

    $this->getJson('/api/v1/rutas?estado=en_curso,pendiente_ubicacion,planificada,completada,cancelada')
        ->assertOk()
        ->assertJsonPath('data.0.id', $ruta->id);
});
