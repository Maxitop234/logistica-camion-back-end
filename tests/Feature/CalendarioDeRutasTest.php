<?php

use App\Models\Administrador;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Sector;
use App\Models\User;
use App\Services\Rutas\CreadorDeRutas;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    // Domingo (día ISO 7).
    $this->travelTo('2026-11-29 12:00:00');
    Http::fake(['*' => Http::response([], 500)]);
    $user = User::factory()->create(['role' => 'administrador']);
    Administrador::factory()->create(['user_id' => $user->id]);
    Sanctum::actingAs($user);
});

function parDeRuta(): array
{
    $chofer = Chofer::factory()->create();
    $camion = Camion::factory()->create(['chofer_actual_id' => $chofer->id]);

    return [
        'chofer_id' => $chofer->id,
        'camion_id' => $camion->id,
        'origen' => ['tipo' => 'manual', 'latitud' => -38.7655, 'longitud' => -72.5865],
    ];
}

it('incluye por calendario los puntos sin medición cuyo sector recolecta ese día', function () {
    $toca = Sector::factory()->dias([7])->create();
    $noToca = Sector::factory()->dias([3])->create();
    $punto = Punto::factory()->sinMedicion()->create(['sector_id' => $toca->id]);
    $otro = Punto::factory()->sinMedicion()->create(['sector_id' => $noToca->id]);
    $sinSector = Punto::factory()->sinMedicion()->sinSector()->create();

    expect($punto->motivoDeInclusion('2026-11-29'))->toBe(Punto::MOTIVO_CALENDARIO)
        ->and($otro->motivoDeInclusion('2026-11-29'))->toBeNull()
        ->and($sinSector->motivoDeInclusion('2026-11-29'))->toBeNull()
        ->and(app(CreadorDeRutas::class)->puntosDisponibles('2026-11-29')->pluck('id')->all())->toBe([$punto->id]);
});

it('con medición vigente solo entran Alto y Lleno aunque el sector recolecte ese día', function () {
    $sector = Sector::factory()->dias([7])->create();
    $medio = Punto::factory()->medio()->create(['sector_id' => $sector->id]);
    $alto = Punto::factory()->create(['sector_id' => $sector->id]);

    expect($medio->motivoDeInclusion('2026-11-29'))->toBeNull()
        ->and($alto->motivoDeInclusion('2026-11-29'))->toBe(Punto::MOTIVO_MEDICION);
});

it('una medición vencida vuelve a contar como desconocida y entra por calendario', function () {
    $sector = Sector::factory()->dias([7])->create();
    $punto = Punto::factory()->medio()->create(['sector_id' => $sector->id]);
    $punto->forceFill(['estado_vigente_hasta' => '2026-11-27 23:59:59'])->saveQuietly();

    expect($punto->fresh()->motivoDeInclusion('2026-11-29'))->toBe(Punto::MOTIVO_CALENDARIO);
});

it('no incluye puntos desactivados ni de sectores inactivos', function () {
    $sector = Sector::factory()->dias([7])->create();
    $inactivo = Sector::factory()->dias([7])->inactivo()->create();
    $off = Punto::factory()->sinMedicion()->create(['sector_id' => $sector->id, 'activo' => false]);
    $enInactivo = Punto::factory()->sinMedicion()->create(['sector_id' => $inactivo->id]);

    expect($off->motivoDeInclusion('2026-11-29'))->toBeNull()
        ->and($enInactivo->motivoDeInclusion('2026-11-29'))->toBeNull();
});

it('genera una ruta con cero sensores y deja los medidos primero', function () {
    $sector = Sector::factory()->dias([7])->create();
    $sinMedir = Punto::factory()->sinMedicion()->count(3)->create(['sector_id' => $sector->id]);
    $lleno = Punto::factory()->lleno()->create(['sector_id' => $sector->id, 'porcentaje_llenado' => 95]);

    $ids = $this->postJson('/api/v1/rutas/generar', [...parDeRuta(), 'fecha_programada' => '2026-11-29', 'cantidad' => 2])
        ->assertCreated()
        ->assertJsonCount(2, 'data.paradas')
        ->json('data.paradas.*.punto.id');

    expect($ids)->toContain($lleno->id)
        ->and(array_intersect($ids, $sinMedir->pluck('id')->all()))->toHaveCount(1);
});

it('el día sin recolección y sin puntos medidos responde con un mensaje claro', function () {
    $sector = Sector::factory()->dias([3])->create();
    Punto::factory()->sinMedicion()->create(['sector_id' => $sector->id]);

    $this->postJson('/api/v1/rutas/generar', [...parDeRuta(), 'fecha_programada' => '2026-11-29'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'No hay puntos para esa fecha: ninguno está en Alto o Lleno y ningún sector sin medición recolecta ese día.');
});

it('el reparto para varios choferes informa los puntos por calendario y su tipo', function () {
    $sector = Sector::factory()->dias([7])->create();
    $punto = Punto::factory()->sinMedicion()->create(['sector_id' => $sector->id, 'tipo_punto' => 'condominio']);
    Punto::factory()->sinMedicion()->create(['sector_id' => Sector::factory()->dias([2])->create()->id]);

    $this->getJson('/api/v1/rutas/multiples/disponibles?fecha_programada=2026-11-29')
        ->assertOk()
        ->assertJsonPath('data.sin_medicion_por_calendario', 1)
        ->assertJsonPath('data.alto', 0)
        ->assertJsonPath('data.puntos.0.id', $punto->id)
        ->assertJsonPath('data.puntos.0.motivo', 'calendario')
        ->assertJsonPath('data.puntos.0.tipo_punto', 'condominio')
        ->assertJsonPath('data.no_disponibles.0.motivo', 'Sin medición y su sector no recolecta ese día');
});

it('no genera rutas para un chofer sin licencia verificada y explica qué hacer', function () {
    $sector = Sector::factory()->dias([7])->create();
    Punto::factory()->sinMedicion()->create(['sector_id' => $sector->id]);
    $mensaje = 'El chofer seleccionado no tiene la licencia de conducir verificada. Pídele que suba el PDF de su licencia y verifícala en Choferes antes de asignarle una ruta.';

    foreach ([Chofer::LICENCIA_PENDIENTE, Chofer::LICENCIA_RECHAZADA] as $estado) {
        $chofer = Chofer::factory()->create(['licencia_estado' => $estado]);
        $camion = Camion::factory()->create(['chofer_actual_id' => $chofer->id]);
        $pedido = ['chofer_id' => $chofer->id, 'camion_id' => $camion->id, 'fecha_programada' => '2026-11-29', 'origen' => ['tipo' => 'manual', 'latitud' => -38.7655, 'longitud' => -72.5865]];

        $this->postJson('/api/v1/rutas/generar', $pedido)->assertUnprocessable()->assertJsonPath('message', $mensaje);
        $this->postJson('/api/v1/rutas/multiples', [
            'fecha_programada' => '2026-11-29',
            'rutas' => [['chofer_id' => $chofer->id, 'camion_id' => $camion->id, 'cantidad' => 1, 'origen' => $pedido['origen']]],
        ])->assertUnprocessable()->assertJsonPath('message', $mensaje);
    }
});
