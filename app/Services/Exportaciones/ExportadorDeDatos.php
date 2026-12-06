<?php

namespace App\Services\Exportaciones;

use App\Services\KpiCalculatorService;
use App\Support\CeldaSegura;
use App\Support\DiaDeNegocio;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

/**
 * Genera el archivo de exportación en PDF, Excel o CSV (zip si hay varias tablas).
 */
class ExportadorDeDatos
{
    /** El PDF es para leer: los listados largos se completan en Excel o CSV. */
    public const MAX_FILAS_PDF = 500;

    public function __construct(
        private readonly CatalogoDeConjuntos $catalogo,
        private readonly KpiCalculatorService $kpis,
    ) {}

    /**
     * @param  list<string>  $conjuntos  Claves de {@see CatalogoDeConjuntos::CONJUNTOS}.
     * @param  list<string>  $kpiIds  Vacío = todos los KPI.
     * @return array{contenido: string, nombre: string, tipo: string}
     */
    public function generar(array $conjuntos, string $formato, CarbonImmutable $inicio, CarbonImmutable $fin, array $kpiIds = []): array
    {
        $dashboard = null;
        $tablas = [];
        foreach ($conjuntos as $conjunto) {
            if ($conjunto === 'kpis') {
                $dashboard = $this->dashboard($inicio, $fin, $kpiIds);
                if ($formato !== 'pdf') {
                    array_push($tablas, ...$this->tablasDeKpi($dashboard));
                }

                continue;
            }
            array_push($tablas, ...$this->catalogo->tablas($conjunto, $inicio, $fin->endOfDay()));
        }

        $base = sprintf(
            '%s_%s_%s',
            count($conjuntos) === 1 ? $conjuntos[0] : 'ecoruta',
            $inicio->format('Y-m-d'),
            $fin->format('Y-m-d'),
        );
        $periodo = [$inicio->format('d-m-Y'), $fin->format('d-m-Y')];
        $generado = DiaDeNegocio::ahora()->format('d-m-Y H:i');

        return match ($formato) {
            'pdf' => ['contenido' => $this->pdf($tablas, $dashboard, $periodo, $generado), 'nombre' => "{$base}.pdf", 'tipo' => 'application/pdf'],
            'xlsx' => ['contenido' => $this->xlsx($tablas, $periodo, $generado), 'nombre' => "{$base}.xlsx", 'tipo' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            default => count($tablas) === 1
                ? ['contenido' => $this->csv($tablas[0], $periodo, $generado), 'nombre' => "{$base}.csv", 'tipo' => 'text/csv; charset=UTF-8']
                : ['contenido' => $this->zip($tablas, $periodo, $generado), 'nombre' => "{$base}.zip", 'tipo' => 'application/zip'],
        };
    }

    /**
     * Una tabla de la sección Reportes tal como se ve: con sus filtros y su
     * orden, completa (sin paginar). Los filtros aplicados quedan escritos en
     * el encabezado del archivo.
     *
     * @param  key-of<CatalogoDeConjuntos::TABLAS>  $clave
     * @param  CarbonImmutable  $inicio  Inicio del primer día; en las tablas sin período, hoy.
     * @param  CarbonImmutable  $fin  Inicio del último día; en las tablas sin período, hoy.
     * @param  array<string, mixed>  $filtros  Valores ya validados.
     * @return array{contenido: string, nombre: string, tipo: string}
     */
    public function generarTabla(string $clave, string $formato, CarbonImmutable $inicio, CarbonImmutable $fin, array $filtros = [], ?string $orden = null, string $direccion = 'asc'): array
    {
        $tabular = $this->catalogo->tablaDeReporte($clave);
        $tabla = $tabular->tablaFiltrada($inicio, $fin->endOfDay(), $filtros, $orden, $direccion);
        $aplicados = $tabular->describirFiltros($filtros);

        $base = sprintf('%s_%s_%s%s', $clave, $inicio->format('Y-m-d'), $fin->format('Y-m-d'), $aplicados === [] ? '' : '_filtrado');
        $periodo = [$inicio->format('d-m-Y'), $fin->format('d-m-Y')];
        $generado = DiaDeNegocio::ahora()->format('d-m-Y H:i');

        return match ($formato) {
            'pdf' => ['contenido' => $this->pdf([$tabla], null, $periodo, $generado, $aplicados), 'nombre' => "{$base}.pdf", 'tipo' => 'application/pdf'],
            'xlsx' => ['contenido' => $this->xlsx([$tabla], $periodo, $generado, $aplicados), 'nombre' => "{$base}.xlsx", 'tipo' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            default => ['contenido' => $this->csv($tabla, $periodo, $generado, $aplicados), 'nombre' => "{$base}.csv", 'tipo' => 'text/csv; charset=UTF-8'],
        };
    }

    /**
     * @param  list<string>  $kpiIds
     * @return array<string, mixed>
     */
    private function dashboard(CarbonImmutable $inicio, CarbonImmutable $fin, array $kpiIds): array
    {
        $dashboard = $this->kpis->calcularDashboard($inicio, $fin, 'semana');
        if ($kpiIds !== []) {
            $dashboard['kpis'] = array_values(array_filter($dashboard['kpis'], fn (array $k): bool => in_array($k['id'], $kpiIds, true)));
            $categorias = array_column($dashboard['kpis'], 'categoria');
            $dashboard['categorias'] = array_values(array_filter($dashboard['categorias'], fn (array $c): bool => in_array($c['id'], $categorias, true)));
        }

        return $dashboard;
    }

    /**
     * @param  array<string, mixed>  $dashboard
     * @return list<Tabla>
     */
    private function tablasDeKpi(array $dashboard): array
    {
        $categorias = array_column($dashboard['categorias'], 'titulo', 'id');
        $resumen = [];
        $metricas = [];
        $detalles = [];

        foreach ($dashboard['kpis'] as $kpi) {
            $resumen[] = [
                $kpi['id'],
                $categorias[$kpi['categoria']] ?? $kpi['categoria'],
                $kpi['titulo'],
                $kpi['sin_datos_suficientes'] ? null : $kpi['valor'],
                $kpi['unidad'],
                $kpi['meta'],
                match ($kpi['semaforo']) {
                    'cumple' => 'Cumple',
                    'cerca' => 'Cerca de meta',
                    'no_cumple' => 'No cumple',
                    default => 'Sin datos suficientes',
                },
                $kpi['tendencia_pct'],
                $kpi['como_se_calcula'],
                $kpi['interpretacion'],
            ];
            foreach ($kpi['metricas_usadas'] as $m) {
                $metricas[] = [$kpi['id'], $m['nombre'], $m['valor_numerico'] ?? null, $m['unidad'] ?? null, (bool) ($m['es_referencia'] ?? false)];
            }
            if (($kpi['tabla']['filas'] ?? []) !== []) {
                $detalles[] = new Tabla(
                    "{$kpi['id']} detalle",
                    $kpi['tabla']['columnas'],
                    array_map(fn (array $fila): array => array_map($this->numeroSiCorresponde(...), array_values($fila)), array_values($kpi['tabla']['filas'])),
                );
            }
        }

        $parametros = [];
        foreach ($dashboard['parametros'] as $p) {
            $parametros[] = [$p['etiqueta'], (float) $p['valor'], $p['unidad'], (bool) $p['es_referencia']];
        }

        return [
            new Tabla('KPI', ['ID', 'Categoría', 'Indicador', 'Valor', 'Unidad', 'Meta', 'Estado', 'Tendencia (%)', 'Cómo se calcula', 'Interpretación'], $resumen),
            new Tabla('Datos usados', ['KPI', 'Dato', 'Valor', 'Unidad', 'Es valor de referencia'], $metricas),
            ...$detalles,
            new Tabla('Parámetros', ['Parámetro', 'Valor', 'Unidad', 'Es valor de referencia'], $parametros),
        ];
    }

    /**
     * Los detalles de KPI llegan formateados (`$1.234`, `12,5`): los que son un
     * número puro (con o sin `$`) vuelven a ser números.
     */
    private function numeroSiCorresponde(mixed $celda): mixed
    {
        if (! is_string($celda) || preg_match('/^\$?(-?(?:\d{1,3}(?:\.\d{3})+|\d+)(?:,\d+)?)$/', $celda, $partes) !== 1) {
            return $celda;
        }

        return (float) str_replace(['.', ','], ['', '.'], $partes[1]);
    }

    /**
     * @param  list<Tabla>  $tablas
     * @param  array{0: string, 1: string}  $periodo
     * @param  list<array{0: string, 1: string}>  $filtros  Filtros aplicados (etiqueta, valor).
     */
    private function xlsx(array $tablas, array $periodo, string $generado, array $filtros = []): string
    {
        $ruta = (string) tempnam(sys_get_temp_dir(), 'exp');
        $negrita = new Style(fontBold: true);
        $fecha = (new Style)->withFormat('dd-mm-yyyy');
        $fechaHora = (new Style)->withFormat('dd-mm-yyyy hh:mm');

        $writer = new Writer;
        $writer->openToFile($ruta);

        $resumen = $writer->getCurrentSheet();
        $resumen->setName('Resumen');
        $resumen->setColumnWidth(32, 1);
        $resumen->setColumnWidth(18, 2);
        $writer->addRow(new Row([new StringCell('EcoRuta Temuco · Exportación', $negrita)]));
        $writer->addRow($this->filaXlsx(['Período desde', $periodo[0]]));
        $writer->addRow($this->filaXlsx(['Período hasta', $periodo[1]]));
        $writer->addRow($this->filaXlsx(['Generado', $generado]));
        foreach ($filtros as [$etiqueta, $valor]) {
            $writer->addRow(new Row([new StringCell("Filtro: {$etiqueta}"), new StringCell($valor)]));
        }
        $writer->addRow(new Row([new EmptyCell(null)]));
        $writer->addRow(new Row([new StringCell('Hoja', $negrita), new StringCell('Filas', $negrita)]));
        $nombres = $this->nombresDeHoja($tablas);
        foreach ($tablas as $i => $tabla) {
            $writer->addRow($this->filaXlsx([$nombres[$i], count($tabla->filas)]));
        }

        foreach ($tablas as $i => $tabla) {
            $hoja = $writer->addNewSheetAndMakeItCurrent();
            $hoja->setName($nombres[$i]);
            $hoja->setSheetView(new SheetView(freezeRow: 2));
            $ultima = max(0, count($tabla->columnas) - 1);
            $hoja->setColumnWidthForRange(20, 1, $ultima + 1);
            $hoja->setAutoFilter(new AutoFilter(0, 1, $ultima, count($tabla->filas) + 1));
            $writer->addRow(new Row(array_map(static fn (string $c): Cell => new StringCell($c, $negrita), $tabla->columnas)));
            foreach ($tabla->filas as $fila) {
                $writer->addRow($this->filaXlsx($fila, $fecha, $fechaHora));
            }
        }

        $writer->close();
        $contenido = (string) file_get_contents($ruta);
        unlink($ruta);

        return $contenido;
    }

    /**
     * Los textos se escriben como celdas de texto (nunca como fórmulas).
     *
     * @param  array<int, mixed>  $valores
     */
    private function filaXlsx(array $valores, ?Style $fecha = null, ?Style $fechaHora = null): Row
    {
        return new Row(array_values(array_map(static fn (mixed $v): Cell => match (true) {
            $v === null || $v === '' => new EmptyCell(null),
            $v instanceof Fecha => new DateTimeCell($v->valor, $v->conHora ? $fechaHora : $fecha),
            is_bool($v) => new StringCell($v ? 'Sí' : 'No'),
            is_int($v), is_float($v) => new NumericCell($v),
            default => new StringCell((string) $v),
        }, $valores)));
    }

    /**
     * Excel limita los nombres de hoja a 31 caracteres, sin repetir ni usar `[]:*?/\`.
     *
     * @param  list<Tabla>  $tablas
     * @return list<string>
     */
    private function nombresDeHoja(array $tablas): array
    {
        $usados = ['resumen' => true];
        $nombres = [];
        foreach ($tablas as $tabla) {
            $base = mb_substr((string) preg_replace('/[\[\]:*?\/\\\\]/', ' ', $tabla->nombre), 0, 28);
            $nombre = $base;
            for ($n = 2; isset($usados[mb_strtolower($nombre)]); $n++) {
                $nombre = "{$base} {$n}";
            }
            $usados[mb_strtolower($nombre)] = true;
            $nombres[] = $nombre;
        }

        return $nombres;
    }

    /**
     * CSV para Excel en español: UTF-8 con BOM, separador `;` y coma decimal.
     *
     * @param  array{0: string, 1: string}  $periodo
     * @param  list<array{0: string, 1: string}>  $filtros  Filtros aplicados (etiqueta, valor).
     */
    private function csv(Tabla $tabla, array $periodo, string $generado, array $filtros = []): string
    {
        $lineas = [
            [$tabla->nombre],
            ['Período', $periodo[0], $periodo[1]],
            ['Generado', $generado],
            ...array_map(static fn (array $f): array => ["Filtro: {$f[0]}", $f[1]], $filtros),
            [],
            $tabla->columnas,
            ...$tabla->filas,
        ];

        $celda = function (mixed $v): string {
            $texto = is_string($v) ? CeldaSegura::texto($v) : $this->texto($v);

            return preg_match('/[;"\r\n]/', $texto) === 1 ? '"'.str_replace('"', '""', $texto).'"' : $texto;
        };

        return "\xEF\xBB\xBF".implode("\r\n", array_map(
            static fn (array $fila): string => implode(';', array_map($celda, $fila)),
            $lineas,
        ))."\r\n";
    }

    private function texto(mixed $v): string
    {
        return match (true) {
            $v === null => '',
            $v instanceof Fecha => $v->texto(),
            is_bool($v) => $v ? 'Sí' : 'No',
            is_float($v) => str_replace('.', ',', (string) $v),
            default => (string) $v,
        };
    }

    /**
     * @param  list<Tabla>  $tablas
     * @param  array{0: string, 1: string}  $periodo
     */
    private function zip(array $tablas, array $periodo, string $generado): string
    {
        $ruta = (string) tempnam(sys_get_temp_dir(), 'exp');
        $zip = new ZipArchive;
        $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $nombres = $this->nombresDeHoja($tablas);
        foreach ($tablas as $i => $tabla) {
            $zip->addFromString(sprintf('%02d_%s.csv', $i + 1, str($nombres[$i])->slug('_')), $this->csv($tabla, $periodo, $generado));
        }
        $zip->close();
        $contenido = (string) file_get_contents($ruta);
        unlink($ruta);

        return $contenido;
    }

    /**
     * @param  list<Tabla>  $tablas
     * @param  array<string, mixed>|null  $dashboard
     * @param  array{0: string, 1: string}  $periodo
     * @param  list<array{0: string, 1: string}>  $filtros  Filtros aplicados (etiqueta, valor).
     */
    private function pdf(array $tablas, ?array $dashboard, array $periodo, string $generado, array $filtros = []): string
    {
        $listados = array_map(fn (Tabla $t): array => [
            'nombre' => $t->nombre,
            'columnas' => $t->columnas,
            'filas' => array_map(fn (array $f): array => array_map($this->texto(...), $f), array_slice($t->filas, 0, self::MAX_FILAS_PDF)),
            'total' => count($t->filas),
        ], $tablas);

        // Solo KPI: el mismo reporte ejecutivo de siempre.
        $pdf = $dashboard !== null && $tablas === []
            ? Pdf::loadView('kpis.reporte_pdf', ['dashboard' => $dashboard, 'generadoEn' => $generado])->setPaper('a4', 'portrait')
            : Pdf::loadView('exportaciones.reporte_pdf', [
                'dashboard' => $dashboard,
                'listados' => $listados,
                'periodo' => $periodo,
                'filtros' => $filtros,
                'generadoEn' => $generado,
            ])->setPaper('a4', 'landscape');

        return $pdf->output();
    }
}
