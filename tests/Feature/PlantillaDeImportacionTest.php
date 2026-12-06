<?php

use App\Models\User;
use App\Services\Importaciones\Campos;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;

/**
 * @return array<string, list<list<mixed>>>
 */
function hojasDePlantilla(string $contenido): array
{
    $ruta = (string) tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($ruta, $contenido);
    $reader = new Reader;
    $reader->open($ruta);
    $hojas = [];
    foreach ($reader->getSheetIterator() as $hoja) {
        foreach ($hoja->getRowIterator() as $fila) {
            $hojas[$hoja->getName()][] = $fila->toArray();
        }
    }
    $reader->close();
    unlink($ruta);

    return $hojas;
}

/**
 * La plantilla con una fila de prueba agregada bajo sus encabezados.
 *
 * @param  list<string>  $encabezados
 * @param  list<string|int>  $fila
 */
function plantillaLlena(array $encabezados, array $fila): string
{
    $ruta = (string) tempnam(sys_get_temp_dir(), 'x');
    $writer = new Writer;
    $writer->openToFile($ruta);
    $writer->addRow(Row::fromValues($encabezados));
    $writer->addRow(Row::fromValues($fila));
    $writer->close();
    $contenido = (string) file_get_contents($ruta);
    unlink($ruta);

    return $contenido;
}

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
});

it('entrega una plantilla por tipo con encabezados que se reconocen solos', function (string $tipo) {
    $respuesta = $this->get("/api/v1/importaciones/{$tipo}/plantilla")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('Content-Disposition', "attachment; filename=\"plantilla_{$tipo}.xlsx\"");
    $hojas = hojasDePlantilla($respuesta->getContent());
    $encabezados = $hojas[ucfirst($tipo)][0];

    expect(array_keys($hojas))->toBe([ucfirst($tipo), 'Instrucciones'])
        ->and($hojas[ucfirst($tipo)])->toHaveCount(1)
        ->and($encabezados)->toBe(array_values(array_column(Campos::POR_TIPO[$tipo], 'etiqueta')))
        ->and(Campos::mapear($tipo, $encabezados))->toBe(array_flip(array_keys(Campos::POR_TIPO[$tipo])))
        ->and(array_column($hojas['Instrucciones'], 0))->toContain(...array_column(Campos::POR_TIPO[$tipo], 'etiqueta'));
})->with(['choferes', 'camiones', 'puntos']);

it('una plantilla llenada pasa la vista previa sin elegir columnas', function (string $tipo, array $valores) {
    $encabezados = hojasDePlantilla($this->get("/api/v1/importaciones/{$tipo}/plantilla")->getContent())[ucfirst($tipo)][0];
    $fila = array_map(fn (string $campo): string|int => $valores[$campo] ?? '', array_keys(Campos::POR_TIPO[$tipo]));
    $archivo = UploadedFile::fake()->createWithContent("plantilla_{$tipo}.xlsx", plantillaLlena($encabezados, $fila));

    $analisis = $this->post("/api/v1/importaciones/{$tipo}/analizar", ['archivo' => $archivo, 'sector' => 'Sector de prueba'])
        ->assertOk()
        ->json('data');

    expect($analisis['resumen']['validas'])->toBe(1)
        ->and($analisis['resumen']['errores'])->toBe(0);
})->with([
    'choferes' => ['choferes', ['nombre' => 'Chofer de Prueba', 'rut' => '11.111.111-1', 'email' => 'chofer.prueba@example.test', 'licencia_clase' => 'A4']],
    'camiones' => ['camiones', ['patente' => 'PRUE01', 'marca' => 'Marca de prueba', 'modelo' => 'Modelo de prueba', 'anio' => 2020, 'capacidad_kg' => 8000, 'arrendado' => 'no', 'arriendo_periodo' => 'mes']],
    'puntos' => ['puntos', ['nombre' => 'Punto de prueba', 'latitud' => '-38.7397', 'longitud' => '-72.5984', 'tipo_punto' => 'calle']],
]);

it('solo la descarga el administrador y para tipos conocidos', function () {
    $this->get('/api/v1/importaciones/rutas/plantilla')->assertNotFound();

    Sanctum::actingAs(User::factory()->create(['role' => 'chofer']));
    $this->getJson('/api/v1/importaciones/camiones/plantilla')->assertForbidden();
});
