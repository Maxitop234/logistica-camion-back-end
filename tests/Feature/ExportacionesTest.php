<?php

use App\Models\Camion;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\Sector;
use App\Models\User;
use App\Services\Exportaciones\CatalogoDeConjuntos;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Reader\XLSX\Reader;

const RANGO = '&fecha_inicio=2026-11-01&fecha_fin=2026-11-30';

beforeEach(function () {
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
    $this->chofer = Chofer::factory()->create(['nombre_cifrado' => '=HYPERLINK("http://malo")']);
    $camion = Camion::factory()->create(['patente' => 'AA1111']);
    CargaCombustible::create([
        'sync_uuid' => (string) Str::uuid(), 'chofer_id' => $this->chofer->id, 'camion_id' => $camion->id,
        'tipo' => 'diesel', 'precio_litro' => 1250, 'monto' => 50000, 'litros' => 40, 'cargada_en' => '2026-11-10T15:00:00Z',
    ]);
});

function xmlDeHoja(string $contenido, int $numero): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($ruta, $contenido);
    $zip = new ZipArchive;
    $zip->open($ruta);
    $xml = (string) $zip->getFromName("xl/worksheets/sheet{$numero}.xml");
    $zip->close();
    unlink($ruta);

    return $xml;
}

/**
 * @return array<string, list<array<int, object>>>
 */
function hojasXlsx(string $contenido): array
{
    $ruta = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($ruta, $contenido);
    $reader = new Reader;
    $reader->open($ruta);
    $hojas = [];
    foreach ($reader->getSheetIterator() as $hoja) {
        foreach ($hoja->getRowIterator() as $fila) {
            $hojas[$hoja->getName()][] = $fila->cells;
        }
    }
    $reader->close();
    unlink($ruta);

    return $hojas;
}

it('exporta Excel con resumen, una hoja por conjunto y celdas tipadas sin fórmulas', function () {
    $respuesta = $this->get('/api/v1/exportaciones?formato=xlsx&conjuntos=choferes,combustible'.RANGO)->assertOk();
    $hojas = hojasXlsx($respuesta->getContent());

    expect(array_keys($hojas))->toBe(['Resumen', 'Choferes', 'Combustible'])
        ->and($hojas['Resumen'][1][1]->getValue())->toBe('01-11-2026')
        // En el archivo la celda es texto (`t="inlineStr"`), no una fórmula (`<f>`).
        ->and(xmlDeHoja($respuesta->getContent(), 2))->toContain('<is><t>=HYPERLINK(')->not->toContain('<f>')
        ->and($hojas['Combustible'][1][0])->toBeInstanceOf(DateTimeCell::class)
        ->and($hojas['Combustible'][1][6])->toBeInstanceOf(NumericCell::class)
        ->and($hojas['Combustible'][1][6]->getValue())->toEqual(50000);
});

it('exporta un CSV con BOM, período y fórmulas neutralizadas', function () {
    $contenido = $this->get('/api/v1/exportaciones?formato=csv&conjuntos=choferes'.RANGO)
        ->assertOk()
        ->getContent();

    expect($contenido)->toStartWith("\xEF\xBB\xBF")
        ->toContain('Período;01-11-2026;30-11-2026')
        ->toContain("\"'=HYPERLINK(")
        ->not->toContain('RUT');
});

it('entrega un zip con un CSV por conjunto', function () {
    $respuesta = $this->get('/api/v1/exportaciones?formato=csv&conjuntos=camiones,combustible'.RANGO)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/zip');

    $ruta = tempnam(sys_get_temp_dir(), 'z');
    file_put_contents($ruta, $respuesta->getContent());
    $zip = new ZipArchive;
    $zip->open($ruta);

    expect($zip->numFiles)->toBe(2)
        ->and($zip->getNameIndex(0))->toBe('01_camiones.csv')
        ->and($zip->getFromIndex(1))->toContain('AA1111');
    $zip->close();
    unlink($ruta);
});

it('genera todos los conjuntos y solo los KPI elegidos', function () {
    Sector::factory()->create();
    $todos = implode(',', array_keys(CatalogoDeConjuntos::CONJUNTOS));

    $hojas = hojasXlsx($this->get("/api/v1/exportaciones?formato=xlsx&conjuntos={$todos}&kpis=KPI-03,KPI-12".RANGO)->assertOk()->getContent());

    expect(array_column(array_map(fn (array $f): array => [$f[0]->getValue()], array_slice($hojas['KPI'], 1)), 0))->toBe(['KPI-03', 'KPI-12'])
        ->and($hojas)->toHaveKeys(['Rutas', 'Paradas', 'Puntos', 'Datos usados', 'Rendimiento por Chofer']);

    $this->get("/api/v1/exportaciones?formato=pdf&conjuntos={$todos}".RANGO)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get('/api/v1/exportaciones?formato=pdf&conjuntos=kpis&kpis=KPI-01'.RANGO)->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('valida la petición y solo la permite al administrador', function () {
    $this->getJson('/api/v1/exportaciones?formato=exe&conjuntos=choferes'.RANGO)->assertUnprocessable();
    $this->getJson('/api/v1/exportaciones?formato=csv&conjuntos=users'.RANGO)->assertUnprocessable();
    $this->getJson('/api/v1/exportaciones?formato=csv&conjuntos=choferes')->assertUnprocessable();

    Sanctum::actingAs($this->chofer->user);
    $this->getJson('/api/v1/exportaciones?formato=csv&conjuntos=choferes'.RANGO)->assertForbidden();
});
