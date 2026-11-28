<?php

use App\Models\Dispositivo;
use App\Models\Punto;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/** Planilla con la misma forma que la de la empresa, con datos de ejemplo. */
function planillaDeSectores(): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'sec');
    $writer = new Writer;
    $writer->openToFile($ruta);
    $writer->addRow(Row::fromValues(['', 'LOCALIZACIÓN DE PUNTOS (EJEMPLO)']));
    $writer->addRow(Row::fromValues(['', 'Sector ', 'UBICACIÓN ', 'N° DE PUNTOS ', 'Periodicidad por semana ', 'N° DE PUNTOS ', 'Periodicidad por semana ', '', 'lunes', 'martes', 'miercoles', 'jueves', 'viernes']));
    $writer->addRow(Row::fromValues(['', 'Sector Ejemplo Uno , Villa', 'https://maps.example.com/lista1', 12, 2, 10, 1, '', '', 'X', '', 'X', '']));
    $writer->addRow(Row::fromValues(['', 'Sector Ejemplo Dos (pasajes)', 'https://maps.example.com/lista2', 8, 3, 8, 3, '', '', '', '', '', '']));
    $writer->addRow(Row::fromValues(['', '', '', 20, 5, 18, 4]));
    $writer->addRow(Row::fromValues(['', '', 'Puntos nuevos', 2]));
    $writer->close();

    return $ruta;
}

it('importa sectores, periodicidad y puntos esperados sin inventar días en el ambiente real', function () {
    config(['app.demo_mode' => false]);

    $this->artisan('sectores:importar-planilla', ['archivo' => planillaDeSectores()])->assertSuccessful();

    expect(Sector::count())->toBe(2);
    $uno = Sector::where('nombre', 'Sector Ejemplo Uno, Villa')->sole();
    expect($uno->puntos_esperados)->toBe(12)
        ->and($uno->periodicidad_semanal)->toBe(2)
        ->and($uno->dias_recoleccion)->toBe([])
        ->and(Sector::where('nombre', 'Sector Ejemplo Dos')->sole()->descripcion)->toBe('pasajes');
});

it('usa los días marcados solo si se piden y no pisa los definidos por el administrador', function () {
    config(['app.demo_mode' => false]);
    Sector::factory()->create(['nombre' => 'Sector Ejemplo Dos', 'dias_recoleccion' => [5], 'periodicidad_semanal' => 1]);

    $this->artisan('sectores:importar-planilla', ['archivo' => planillaDeSectores(), '--con-dias' => true])->assertSuccessful();

    expect(Sector::where('nombre', 'Sector Ejemplo Uno, Villa')->sole()->dias_recoleccion)->toBe([2, 4])
        ->and(Sector::where('nombre', 'Sector Ejemplo Dos')->sole()->dias_recoleccion)->toBe([5]);
});

it('en la demostración reparte días según la periodicidad', function () {
    config(['app.demo_mode' => true]);

    $this->artisan('sectores:importar-planilla', ['archivo' => planillaDeSectores()])->assertSuccessful();

    expect(Sector::where('nombre', 'Sector Ejemplo Dos')->sole()->dias_recoleccion)->toHaveCount(3);
});

function csvDePuntosDeEjemplo(): UploadedFile
{
    $filas = ['Title,Note,URL,Comment'];
    for ($i = 0; $i < 10; $i++) {
        $filas[] = "Importado {$i},,\"https://www.google.com/maps/search/-38.73{$i}00,-72.6{$i}000\",";
    }

    return UploadedFile::fake()->createWithContent('Sector Ejemplo.csv', implode("\n", $filas));
}

it('en la demostración los puntos importados reemplazan a los de ejemplo con niveles variados', function () {
    config(['app.demo_mode' => true, 'app.demo.admin_email' => 'admin@example.com', 'app.demo.admin_password' => 'Clave-de-prueba-123', 'app.demo.chofer_password' => 'Clave-de-prueba-456']);
    $this->seed(DemoSeeder::class);
    $sensores = Dispositivo::whereNotNull('punto_id')->count();
    Sanctum::actingAs(User::where('role', 'administrador')->firstOrFail());

    $this->post('/api/v1/importaciones/puntos/confirmar', ['archivo' => csvDePuntosDeEjemplo()], ['Accept' => 'application/json'])->assertOk();

    expect(Punto::where('activo', true)->whereNull('codigo_externo')->count())->toBe(0)
        ->and(Punto::where('activo', true)->count())->toBe(10)
        ->and(Punto::where('activo', true)->distinct()->pluck('estado_llenado')->sort()->values()->all())->toBe(['alto', 'bajo', 'lleno', 'medio', 'vacio'])
        ->and(Dispositivo::whereIn('punto_id', Punto::where('activo', true)->pluck('id'))->count())->toBe(min(10, $sensores));

    // Volver a sembrar no resucita los puntos de ejemplo.
    $this->seed(DemoSeeder::class);
    expect(Punto::where('activo', true)->count())->toBe(10);
});

it('en el ambiente real los puntos importados quedan sin medición', function () {
    config(['app.demo_mode' => false]);
    Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));

    $this->post('/api/v1/importaciones/puntos/confirmar', ['archivo' => csvDePuntosDeEjemplo()], ['Accept' => 'application/json'])->assertOk();

    expect(Punto::whereNotNull('porcentaje_llenado')->count())->toBe(0);
});
