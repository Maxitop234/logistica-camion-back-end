<?php

use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\PuntoPorUbicar;
use App\Models\Sector;
use App\Models\User;
use App\Services\Puntos\ExtractorDeCoordenadas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

beforeEach(function () {
    // Ambiente real: no se generan datos de ejemplo.
    config(['app.demo_mode' => false]);
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
});

function csv(string $nombre, string $contenido): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nombre, $contenido);
}

/** CSV como el de Google Takeout (datos de ejemplo). */
function takeout(): UploadedFile
{
    return csv('Sector Ejemplo.csv', implode("\n", [
        'Title,Note,URL,Comment',
        'Punto con búsqueda,,"https://www.google.com/maps/search/-38.7400000,-72.6000000",',
        'Punto con arroba,nota,"https://www.google.com/maps/place/X/@-38.7300000,-72.5900000,17z",',
        '"-38.7200000,-72.5800000",,,',
        'Punto sin coordenadas,,"https://www.google.com/maps/place/Algo/data=!4m2!3m1!1s0x123",',
        'Punto lejano,,"https://maps.google.com/?q=-33.45,-70.66",',
    ]));
}

it('lee coordenadas de distintas URL de Google Maps', function (string $url, ?array $esperado) {
    expect((new ExtractorDeCoordenadas)->desdeUrl($url))->toBe($esperado);
})->with([
    ['https://www.google.com/maps/@-38.7,-72.6,15z', ['latitud' => -38.7, 'longitud' => -72.6]],
    ['https://www.google.com/maps/search/-38.7,+-72.6', ['latitud' => -38.7, 'longitud' => -72.6]],
    ['https://maps.google.com/?q=-38.7,-72.6', ['latitud' => -38.7, 'longitud' => -72.6]],
    ['https://www.google.com/maps/place/X/@-1.5,-2.5,1z/data=!3d-38.7!4d-72.6', ['latitud' => -38.7, 'longitud' => -72.6]],
    ['https://www.google.com/maps/place/Sin+coordenadas', null],
]);

it('la vista previa de un CSV de Takeout no guarda nada y clasifica las filas', function () {
    $this->post('/api/v1/importaciones/puntos/analizar', ['archivo' => takeout()], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.resumen', ['validas' => 3, 'sin_ubicacion' => 1, 'duplicadas' => 0, 'errores' => 1])
        ->assertJsonPath('data.sectores_nuevos', ['Sector Ejemplo']);

    expect(Punto::count())->toBe(0)->and(Sector::count())->toBe(0);
});

it('al confirmar guarda sin inventar días ni niveles y no duplica al repetir', function () {
    $this->post('/api/v1/importaciones/puntos/confirmar', ['archivo' => takeout()], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.creados', 3)
        ->assertJsonPath('data.sin_ubicacion', 1)
        ->assertJsonPath('data.omitidos', 1);

    $sector = Sector::sole();
    expect($sector->nombre)->toBe('Sector Ejemplo')
        ->and($sector->dias_recoleccion)->toBe([])
        ->and(Punto::whereNotNull('porcentaje_llenado')->count())->toBe(0)
        ->and(PuntoPorUbicar::sole()->nombre)->toBe('Punto sin coordenadas');

    $this->post('/api/v1/importaciones/puntos/confirmar', ['archivo' => takeout()], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.creados', 0)
        ->assertJsonPath('data.sin_ubicacion', 0);

    $pendiente = PuntoPorUbicar::sole();
    $this->postJson("/api/v1/puntos-por-ubicar/{$pendiente->id}/ubicar", ['latitud' => 10, 'longitud' => 10])->assertUnprocessable();
    $this->postJson("/api/v1/puntos-por-ubicar/{$pendiente->id}/ubicar", ['latitud' => -38.75, 'longitud' => -72.61])->assertCreated();
    expect(Punto::count())->toBe(4)->and(PuntoPorUbicar::count())->toBe(0);
});

it('geocodifica si se pide y marca el punto por revisar', function () {
    Http::fake(['*' => Http::response([['lat' => '-38.75', 'lon' => '-72.62']])]);

    $this->post('/api/v1/importaciones/puntos/confirmar', [
        'archivo' => csv('puntos.csv', "nombre,direccion\nPunto ejemplo,Calle Ficticia 100\n"),
        'geocodificar' => '1',
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.geocodificados', 1);

    expect(Punto::sole()->requiere_revision)->toBeTrue();
});

it('importa choferes con sinónimos, genera claves y entrega las credenciales una vez', function () {
    $archivo = csv('choferes.csv', "E-Mail;Fono;Conductor;R.U.N\nuno@example.com;+56900000000;Chofer De Ejemplo;12.345.678-5\nmalo;;Otro;1-1\n");

    $mapeo = $this->post('/api/v1/importaciones/choferes/analizar', ['archivo' => $archivo], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.resumen.errores', 1)
        ->json('data.campos');
    // El mapeo elegido a mano en la vista previa manda sobre la detección.
    expect(collect($mapeo)->firstWhere('clave', 'email')['columna'])->toBe(0);

    $credenciales = $this->post('/api/v1/importaciones/choferes/confirmar', [
        'archivo' => $archivo,
        'mapeo' => json_encode(['rut' => 3]),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.creados', 1)->json('data.credenciales');

    $user = User::where('email', 'uno@example.com')->sole();
    expect(Hash::check($credenciales[0]['password'], $user->password))->toBeTrue()
        ->and($user->debe_cambiar_password)->toBeTrue()
        ->and(Chofer::sole()->licencia_clase)->toBeNull();
});

it('importa camiones desde Excel y descarta patentes repetidas', function () {
    Camion::factory()->create(['patente' => 'AA1111']);
    $ruta = tempnam(sys_get_temp_dir(), 'imp');
    $writer = new Writer;
    $writer->openToFile($ruta);
    $writer->addRow(Row::fromValues(['Placa', 'Marca', 'Modelo', 'Año', 'Capacidad', 'Arrendado', 'Arriendo']));
    $writer->addRow(Row::fromValues(['bb2222', 'Marca', 'Modelo', 2020, '5.500', 'no', 90000]));
    $writer->addRow(Row::fromValues(['AA-11.11', 'Marca', 'Modelo', 2020, 4000, 'sí', '']));
    $writer->close();

    $this->post('/api/v1/importaciones/camiones/confirmar', [
        'archivo' => new UploadedFile($ruta, 'camiones.xlsx', null, null, true),
    ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.creados', 1)->assertJsonPath('data.omitidos', 1);

    $camion = Camion::where('patente', 'BB2222')->sole();
    expect((float) $camion->capacidad_kg)->toBe(5500.0)->and($camion->arrendado)->toBeFalse()->and($camion->costo_arriendo_diario)->toBeNull();
});

it('rechaza archivos no permitidos y a los no administradores', function () {
    $this->post('/api/v1/importaciones/puntos/analizar', ['archivo' => csv('malo.php', '<?php')], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post('/api/v1/importaciones/puntos/analizar', ['archivo' => csv('roto.xlsx', 'no es excel')], ['Accept' => 'application/json'])->assertUnprocessable();

    Sanctum::actingAs(User::factory()->create(['role' => 'chofer']));
    $this->post('/api/v1/importaciones/puntos/analizar', ['archivo' => takeout()], ['Accept' => 'application/json'])->assertForbidden();
});
