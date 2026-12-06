<?php

use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\DesvioRuta;
use App\Models\Dispositivo;
use App\Models\LecturaPunto;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Models\Sector;
use App\Models\User;
use App\Services\Exportaciones\CatalogoDeConjuntos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Datos de noviembre con dos rutas dentro del período y una fuera, para que
 * cada conjunto tenga filas que incluir y filas que dejar fuera.
 *
 * @return array{sector: Sector, ana: Chofer, beto: Chofer, c1: Camion, c2: Camion}
 */
function datosDeReporte(): array
{
    $sector = Sector::factory()->create(['nombre' => 'Sector Centro']);
    $p1 = Punto::factory()->create(['nombre' => 'Punto Plaza', 'sector_id' => $sector->id, 'direccion' => 'Bulnes 100']);
    $p2 = Punto::factory()->create(['nombre' => 'Punto Feria', 'sector_id' => $sector->id, 'direccion' => 'Lautaro 200', 'estado_llenado' => null, 'porcentaje_llenado' => null]);
    Dispositivo::factory()->create(['punto_id' => $p1->id, 'codigo_hardware' => 'ECO-AAAA0001']);

    $ana = Chofer::factory()->sinLicencia()->create(['nombre_cifrado' => 'Ana Rojas']);
    $beto = Chofer::factory()->sinLicencia()->create(['nombre_cifrado' => 'Beto Díaz', 'licencia_clase' => null]);
    $c1 = Camion::factory()->create(['patente' => 'BB2222', 'chofer_actual_id' => $ana->id]);
    $c2 = Camion::factory()->create(['patente' => 'AA1111']);

    $ruta = fn (Chofer $chofer, Camion $camion, string $fecha, string $estado, array $extra = []): Ruta => Ruta::create([
        'camion_id' => $camion->id, 'chofer_id' => $chofer->id, 'fecha_programada' => $fecha, 'estado' => $estado,
        'total_puntos_evaluados' => 2, 'puntos_incluidos_count' => 2, 'puntos_excluidos_count' => 0,
        'distancia_estimada_km' => 12.5, 'distancia_real_km' => 13.25, 'duracion_estimada_min' => 45,
        ...$extra,
    ]);

    $r1 = $ruta($ana, $c1, '2026-11-10', Ruta::ESTADO_COMPLETADA, [
        'hora_inicio_real' => Carbon::parse('2026-11-10T12:00:00Z'), 'hora_termino_real' => Carbon::parse('2026-11-10T14:30:00Z'),
    ]);
    $r2 = $ruta($beto, $c2, '2026-11-05', Ruta::ESTADO_CANCELADA, ['motivo_cancelacion' => 'Lluvia']);
    $fuera = $ruta($ana, $c1, '2026-10-20', Ruta::ESTADO_COMPLETADA);

    // Paradas creadas en desorden para comprobar el orden de salida.
    RutaPunto::create([
        'ruta_id' => $r1->id, 'punto_id' => $p2->id, 'orden_parada' => 2, 'estado_llenado_inicial' => Punto::ESTADO_ALTO,
        'estado_parada' => RutaPunto::ESTADO_OMITIDO, 'observaciones' => 'Portón cerrado',
    ]);
    RutaPunto::create([
        'ruta_id' => $r1->id, 'punto_id' => $p1->id, 'orden_parada' => 1, 'estado_llenado_inicial' => Punto::ESTADO_LLENO,
        'estado_parada' => RutaPunto::ESTADO_RECOLECTADO, 'porcentaje_llenado_al_vaciar' => 93,
        'hora_real_recoleccion' => Carbon::parse('2026-11-10T13:00:00Z'),
    ]);
    RutaPunto::create([
        'ruta_id' => $r2->id, 'punto_id' => $p1->id, 'orden_parada' => 1, 'estado_llenado_inicial' => Punto::ESTADO_ALTO,
        'estado_parada' => RutaPunto::ESTADO_PENDIENTE,
    ]);
    RutaPunto::create([
        'ruta_id' => $fuera->id, 'punto_id' => $p1->id, 'orden_parada' => 1, 'estado_llenado_inicial' => Punto::ESTADO_ALTO,
        'estado_parada' => RutaPunto::ESTADO_RECOLECTADO, 'porcentaje_llenado_al_vaciar' => 75,
        'hora_real_recoleccion' => Carbon::parse('2026-10-20T13:00:00Z'),
    ]);

    foreach ([['2026-11-09T10:00:00Z', 40], ['2026-11-10T10:00:00Z', 92], ['2026-10-01T10:00:00Z', 10]] as [$medido, $nivel]) {
        LecturaPunto::create([
            'punto_id' => $p1->id, 'origen' => Punto::ORIGEN_SENSOR_IOT, 'distancia_cm' => 30.5,
            'porcentaje_llenado' => $nivel, 'estado_llenado' => $nivel >= 90 ? Punto::ESTADO_LLENO : Punto::ESTADO_BAJO,
            'bateria_voltaje' => 3.7, 'rssi_dbm' => -67, 'medido_en' => Carbon::parse($medido),
        ]);
    }

    foreach ([['2026-11-10T15:00:00Z', $ana, $c1], ['2026-11-03T15:00:00Z', $beto, $c2], ['2026-10-03T15:00:00Z', $ana, $c1]] as [$cuando, $chofer, $camion]) {
        CargaCombustible::create([
            'sync_uuid' => (string) Str::uuid(), 'chofer_id' => $chofer->id, 'camion_id' => $camion->id, 'ruta_id' => $r1->id,
            'tipo' => 'diesel', 'precio_litro' => 1250, 'monto' => 50000, 'litros' => 40, 'cargada_en' => $cuando,
        ]);
    }

    foreach ([['2026-11-10T13:10:00Z', $r1, $ana, $c1], ['2026-10-20T13:10:00Z', $fuera, $ana, $c1]] as [$inicio, $r, $chofer, $camion]) {
        DesvioRuta::create([
            'ruta_id' => $r->id, 'chofer_id' => $chofer->id, 'camion_id' => $camion->id,
            'inicio_en' => $inicio, 'fin_en' => Carbon::parse($inicio)->addMinutes(5),
            'distancia_m' => 420, 'max_separacion_m' => 180, 'geometria_real' => 'LINESTRING(-72.6 -38.74,-72.59 -38.73)',
            'clave_tramo' => 'a|b', 'centro_latitud' => -38.735, 'centro_longitud' => -72.595,
            'motivo_codigo' => DesvioRuta::MOTIVO_CALLE_SENTIDO, 'motivo_texto' => 'Calle en otro sentido',
        ]);
    }

    return compact('sector', 'ana', 'beto', 'c1', 'c2');
}

/**
 * @return array{0: CarbonImmutable, 1: CarbonImmutable}
 */
function periodoDeNoviembre(): array
{
    return [
        CarbonImmutable::parse('2026-11-01 00:00:00', 'America/Santiago'),
        CarbonImmutable::parse('2026-11-30 00:00:00', 'America/Santiago')->endOfDay(),
    ];
}

it('arma cada tabla igual leyendo la consulta completa o página por página', function () {
    datosDeReporte();
    [$inicio, $fin] = periodoDeNoviembre();
    $catalogo = app(CatalogoDeConjuntos::class);

    foreach (array_keys(CatalogoDeConjuntos::TABULARES) as $conjunto) {
        foreach ($catalogo->tabulares($conjunto) as $tabular) {
            $completa = $tabular->tabla($inicio, $fin);
            $paginada = [];
            $pagina = 1;
            do {
                $resultado = $tabular->consulta($inicio, $fin)->paginate(1, page: $pagina++);
                array_push($paginada, ...$tabular->filas($resultado->getCollection()));
            } while ($resultado->hasMorePages());

            expect($completa->filas)->not->toBeEmpty()
                ->and($paginada)->toEqual($completa->filas)
                ->and($resultado->total())->toBe(count($completa->filas));
            foreach ($completa->filas as $fila) {
                expect($fila)->toHaveCount(count($completa->columnas));
            }
        }
    }
});

it('deja fuera lo que no es del período y respeta el orden de cada ruta', function () {
    datosDeReporte();
    [$inicio, $fin] = periodoDeNoviembre();
    $catalogo = app(CatalogoDeConjuntos::class);
    $tabla = fn (string $conjunto, int $indice = 0) => $catalogo->tablas($conjunto, $inicio, $fin)[$indice];

    [$rutas, $paradas] = $catalogo->tablas('rutas', $inicio, $fin);
    expect(array_column($rutas->filas, 2))->toBe([Ruta::ESTADO_CANCELADA, Ruta::ESTADO_COMPLETADA])
        ->and(array_map(fn (array $f): array => [$f[5], $f[6]], $rutas->filas))->toBe([[1, 0], [2, 1]])
        ->and(array_map(fn (array $f): array => [$f[2], $f[3]], $paradas->filas))->toBe([[1, 'Punto Plaza'], [1, 'Punto Plaza'], [2, 'Punto Feria']])
        ->and($tabla('recolecciones')->filas)->toHaveCount(1)
        ->and(array_column($tabla('lecturas')->filas, 5))->toBe([40, 92])
        ->and(array_column($tabla('combustible')->filas, 1))->toBe(['AA1111', 'BB2222'])
        ->and(array_map(fn (array $f): array => [$f[3], $f[4]], $tabla('desvios')->filas))->toBe([['Ana Rojas', 'BB2222']])
        ->and(array_column($tabla('camiones')->filas, 1))->toBe(['AA1111', 'BB2222'])
        ->and(array_column($tabla('choferes')->filas, 3))->toBe(['A4', 'Pendiente']);
});

it('solo los listados son consultas y los agregados siguen calculándose', function () {
    $catalogo = app(CatalogoDeConjuntos::class);

    expect(array_diff(array_keys(CatalogoDeConjuntos::TABULARES), array_keys(CatalogoDeConjuntos::CONJUNTOS)))->toBe([])
        ->and($catalogo->tabulares('contenedores'))->toBe([])
        ->and($catalogo->tabulares('kpis'))->toBe([])
        ->and($catalogo->tabulares('rutas'))->toHaveCount(2);
});

describe('API de reportes', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
        $this->datos = datosDeReporte();
    });

    $noviembre = 'fecha_inicio=2026-11-01&fecha_fin=2026-11-30';

    it('lista las tablas con columnas, filtros y orden', function () {
        $tablas = collect($this->getJson('/api/v1/reportes')->assertOk()->json('data'))->keyBy('clave');

        expect($tablas->keys()->all())->toBe(array_keys(CatalogoDeConjuntos::TABLAS))
            ->and($tablas['paradas']['conjunto'])->toBe('rutas')
            ->and($tablas['puntos']['usa_periodo'])->toBeFalse()
            ->and($tablas['lecturas']['usa_periodo'])->toBeTrue()
            ->and($tablas['camiones']['ordenables'])->toContain('Patente');

        $chofer = collect($tablas['combustible']['filtros'])->firstWhere('clave', 'chofer');
        expect($chofer['tipo'])->toBe('seleccion')
            ->and(array_column($chofer['opciones'], 'etiqueta'))->toBe(['Ana Rojas', 'Beto Díaz']);
    });

    it('entrega una página con fechas ISO y el total', function () use ($noviembre) {
        $respuesta = $this->getJson("/api/v1/reportes/lecturas?{$noviembre}&por_pagina=1&pagina=2")->assertOk();

        expect($respuesta->json('meta'))->toBe(['pagina' => 2, 'por_pagina' => 1, 'total' => 2, 'ultima_pagina' => 2])
            ->and($respuesta->json('data.columnas.0'))->toBe('Fecha y hora')
            ->and($respuesta->json('data.filas'))->toHaveCount(1)
            ->and($respuesta->json('data.filas.0.0'))->toBe('2026-11-10T10:00:00Z')
            ->and($respuesta->json('data.filas.0.5'))->toBe(92);

        expect($this->getJson("/api/v1/reportes/rutas?{$noviembre}")->json('data.filas.0.1'))->toBe('2026-11-05');
    });

    it('aplica los filtros de cada tabla en la base de datos', function () use ($noviembre) {
        $filas = fn (string $tabla, string $consulta): array => $this->getJson("/api/v1/reportes/{$tabla}?{$consulta}")->assertOk()->json('data.filas');
        ['sector' => $sector, 'beto' => $beto, 'c1' => $c1] = $this->datos;

        expect(array_column($filas('puntos', 'filtros[buscar]=plaza'), 1))->toBe(['Punto Plaza'])
            ->and(array_column($filas('puntos', 'filtros[buscar]=lautaro'), 1))->toBe(['Punto Feria'])
            ->and($filas('puntos', 'filtros[buscar]=%25'))->toBe([])
            ->and(array_column($filas('puntos', 'filtros[estado_llenado]=sin_medicion'), 1))->toBe(['Punto Feria'])
            ->and(array_column($filas('puntos', 'filtros[con_sensor]=1'), 1))->toBe(['Punto Plaza'])
            ->and(array_column($filas('puntos', 'filtros[con_sensor]=0&filtros[sector]='.$sector->id), 1))->toBe(['Punto Feria'])
            ->and(array_column($filas('choferes', 'filtros[cuenta_activa]=1&filtros[estado_licencia]=pendiente'), 1))->toBe(['Ana Rojas', 'Beto Díaz'])
            ->and(array_column($filas('combustible', "{$noviembre}&filtros[chofer]={$beto->id}"), 1))->toBe(['AA1111'])
            ->and(array_column($filas('rutas', "{$noviembre}&filtros[estado]=cancelada"), 3))->toBe(['Beto Díaz'])
            ->and(array_column($filas('paradas', "{$noviembre}&filtros[estado]=omitido"), 3))->toBe(['Punto Feria'])
            ->and(array_column($filas('paradas', "{$noviembre}&filtros[camion]={$c1->id}"), 2))->toBe([1, 2])
            ->and($filas('recolecciones', "{$noviembre}&filtros[sector]={$sector->id}&filtros[camion]={$c1->id}"))->toHaveCount(1)
            ->and($filas('lecturas', "{$noviembre}&filtros[punto]=feria"))->toBe([])
            ->and($filas('desvios', "{$noviembre}&filtros[revisado]=0"))->toHaveCount(1)
            ->and($filas('desvios', "{$noviembre}&filtros[revisado]=1"))->toBe([]);
    });

    it('ordena por las columnas permitidas', function () use ($noviembre) {
        expect(array_column($this->getJson('/api/v1/reportes/camiones?orden=Patente&direccion=desc')->json('data.filas'), 1))->toBe(['BB2222', 'AA1111'])
            ->and(array_column($this->getJson("/api/v1/reportes/combustible?{$noviembre}&orden=Fecha y hora&direccion=desc")->json('data.filas'), 1))->toBe(['BB2222', 'AA1111'])
            ->and(array_column($this->getJson("/api/v1/reportes/paradas?{$noviembre}&orden=Nivel al vaciar (%)&direccion=desc")->json('data.filas'), 7))->toBe([93, null, null]);
    });

    it('valida período, filtros y orden', function () use ($noviembre) {
        $this->getJson('/api/v1/reportes/lecturas')->assertUnprocessable()->assertJsonValidationErrors(['fecha_inicio', 'fecha_fin']);
        $this->getJson('/api/v1/reportes/puntos')->assertOk();
        $this->getJson("/api/v1/reportes/lecturas?{$noviembre}&filtros[rut]=1")->assertUnprocessable()->assertJsonValidationErrors('filtros');
        $this->getJson("/api/v1/reportes/lecturas?{$noviembre}&filtros[origen]=inventado")->assertUnprocessable()->assertJsonValidationErrors('filtros.origen');
        $this->getJson("/api/v1/reportes/combustible?{$noviembre}&filtros[chofer]=999999")->assertUnprocessable()->assertJsonValidationErrors('filtros.chofer');
        $this->getJson('/api/v1/reportes/choferes?orden=Nombre')->assertUnprocessable()->assertJsonValidationErrors('orden');
        $this->getJson('/api/v1/reportes/choferes?por_pagina=500')->assertUnprocessable()->assertJsonValidationErrors('por_pagina');
        $this->getJson('/api/v1/reportes/users')->assertNotFound();
    });

    it('solo la permite al administrador', function () {
        Sanctum::actingAs($this->datos['ana']->user);
        $this->getJson('/api/v1/reportes')->assertForbidden();
        $this->getJson('/api/v1/reportes/puntos')->assertForbidden();
    });
});

/**
 * @return array<string, list<list<mixed>>>
 */
function hojasDelExcelDeReporte(string $contenido): array
{
    $ruta = (string) tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($ruta, $contenido);
    $reader = new XlsxReader;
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

describe('exportación de una tabla de reportes', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create(['role' => 'administrador']));
        $this->datos = datosDeReporte();
    });

    $noviembre = 'fecha_inicio=2026-11-01&fecha_fin=2026-11-30';

    it('descarga en Excel exactamente lo que muestra la vista, con los filtros en el resumen', function () use ($noviembre) {
        $consulta = "{$noviembre}&filtros[estado]=omitido&filtros[camion]={$this->datos['c1']->id}";
        $vista = $this->getJson("/api/v1/reportes/paradas?{$consulta}")->assertOk();

        $respuesta = $this->get("/api/v1/exportaciones?formato=xlsx&tabla=paradas&{$consulta}")
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="paradas_2026-11-01_2026-11-30_filtrado.xlsx"');
        $hojas = hojasDelExcelDeReporte($respuesta->getContent());

        expect(array_keys($hojas))->toBe(['Resumen', 'Paradas'])
            ->and($hojas['Resumen'])->toContain(['Filtro: Estado', 'Omitida'], ['Filtro: Camión', 'BB2222'])
            ->and($hojas['Paradas'][0])->toBe($vista->json('data.columnas'))
            ->and(count($hojas['Paradas']) - 1)->toBe($vista->json('meta.total'))
            ->and(array_column(array_slice($hojas['Paradas'], 1), 3))->toBe(array_column($vista->json('data.filas'), 3));
    });

    it('respeta el orden y neutraliza fórmulas en los filtros del CSV', function () {
        $contenido = $this->get('/api/v1/exportaciones?formato=csv&tabla=camiones&orden=Patente&direccion=desc')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->getContent();
        expect(strpos($contenido, 'BB2222'))->toBeLessThan(strpos($contenido, 'AA1111'))
            ->and($contenido)->not->toContain('Filtro:');

        $buscado = $this->get('/api/v1/exportaciones?formato=csv&tabla=puntos&filtros[buscar]=%3Dcmd')->assertOk()->getContent();
        expect($buscado)->toContain("Filtro: Nombre o dirección;'=cmd")
            ->not->toContain('Punto Plaza');
    });

    it('genera el PDF de una tabla filtrada', function () use ($noviembre) {
        $this->get("/api/v1/exportaciones?formato=pdf&tabla=lecturas&{$noviembre}&filtros[origen]=sensor_iot")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    });

    it('valida la combinación de tabla, conjuntos, período y filtros', function () use ($noviembre) {
        $this->getJson("/api/v1/exportaciones?formato=xlsx&tabla=puntos&conjuntos=puntos&{$noviembre}")->assertUnprocessable()->assertJsonValidationErrors('conjuntos');
        $this->getJson("/api/v1/exportaciones?formato=xlsx&conjuntos=puntos&filtros[buscar]=x&{$noviembre}")->assertUnprocessable()->assertJsonValidationErrors('filtros');
        $this->getJson('/api/v1/exportaciones?formato=xlsx&tabla=lecturas')->assertUnprocessable()->assertJsonValidationErrors(['fecha_inicio', 'fecha_fin']);
        $this->getJson("/api/v1/exportaciones?formato=xlsx&tabla=lecturas&{$noviembre}&filtros[chofer]=1")->assertUnprocessable()->assertJsonValidationErrors('filtros');
        $this->getJson("/api/v1/exportaciones?formato=xlsx&tabla=users&{$noviembre}")->assertUnprocessable()->assertJsonValidationErrors('tabla');
        $this->get('/api/v1/exportaciones?formato=xlsx&tabla=puntos')->assertOk();
    });

    it('audita la exportación sin guardar el texto buscado', function () {
        $this->get('/api/v1/exportaciones?formato=csv&tabla=puntos&filtros[buscar]=Bulnes&filtros[activo]=1')->assertOk();

        expect(AuditLog::query()->where('accion', 'datos_exportados')->latest('id')->first()->detalles)
            ->toEqual(['tabla' => 'puntos', 'formato' => 'csv', 'filtros' => ['buscar', 'activo']]);
    });
});
