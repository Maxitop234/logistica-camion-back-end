<?php

namespace App\Services\Puntos;

use App\Models\Sector;
use App\Services\Importaciones\Campos;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Lee el libro de «georreferenciación de rutas» de la empresa: una fila por
 * sector con, para el mes más reciente (el primero de la izquierda), el número
 * de puntos y la periodicidad semanal, más el enlace a su lista de Google Maps.
 *
 * El libro no trae coordenadas y las listas no se descargan automáticamente.
 * No se asignan días de recolección, salvo que se pida tomar los marcados en
 * la planilla (columnas lunes a viernes) o, en la demostración, repartirlos.
 */
class ImportadorDePlanillaDeSectores
{
    private const DIAS = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6];

    /** Reparto de ejemplo (solo demostración) según las veces por semana. */
    private const REPARTO_DEMO = [
        1 => [[1], [2], [3], [4], [5]],
        2 => [[1, 4], [2, 5], [1, 3], [3, 5], [2, 4]],
        3 => [[1, 3, 5], [2, 4, 6]],
    ];

    /**
     * @throws ArchivoDeImportacionInvalido
     */
    public function importar(string $ruta, bool $conDias = false, bool $simular = false): ReporteDeImportacion
    {
        $filas = $this->leer($ruta);
        $reporte = new ReporteDeImportacion($simular);
        $demo = (bool) config('app.demo_mode');

        DB::beginTransaction();
        try {
            $existentes = Sector::query()->get()->keyBy(fn (Sector $s): string => Sector::claveDeNombre($s->nombre));
            foreach ($filas as $i => $fila) {
                $sector = $existentes->get(Sector::claveDeNombre($fila['nombre']))
                    ?? new Sector([...$this->nombreYDescripcion($fila['nombre']), 'dias_recoleccion' => [], 'activo' => true]);

                $sector->periodicidad_semanal = $fila['periodicidad'];
                $sector->puntos_esperados = $fila['puntos'];

                // Los días que ya definió el administrador no se tocan.
                if (($sector->dias_recoleccion ?? []) === []) {
                    if ($conDias && $fila['dias'] !== []) {
                        $sector->dias_recoleccion = $fila['dias'];
                    } elseif ($demo) {
                        $opciones = self::REPARTO_DEMO[$fila['periodicidad']] ?? [range(1, min(7, $fila['periodicidad']))];
                        $sector->dias_recoleccion = $fila['dias'] !== [] ? $fila['dias'] : $opciones[$i % count($opciones)];
                    }
                }

                $accion = ! $sector->exists ? 'creado' : ($sector->isDirty() ? 'actualizado' : 'sin cambios');
                match ($accion) {
                    'creado' => $reporte->creados++,
                    'actualizado' => $reporte->actualizados++,
                    default => $reporte->sinCambios++,
                };
                if ($accion !== 'sin cambios') {
                    $sector->save();
                }

                $reporte->filas[] = [
                    'sector' => $sector->nombre,
                    'dias' => $sector->nombresDias() === [] ? 'por definir' : implode(', ', $sector->nombresDias()),
                    'frecuencia_semanal' => $fila['periodicidad'],
                    'puntos_esperados' => $fila['puntos'],
                    'resultado' => $accion,
                    'lista' => $fila['lista'],
                ];
            }
        } catch (Throwable $error) {
            DB::rollBack();

            throw $error;
        }
        $simular ? DB::rollBack() : DB::commit();

        return $reporte;
    }

    /**
     * @return list<array{nombre: string, puntos: int, periodicidad: int, dias: array<int, int>, lista: string|null}>
     *
     * @throws ArchivoDeImportacionInvalido
     */
    private function leer(string $ruta): array
    {
        try {
            $reader = new Reader;
            $reader->open($ruta);
            $registros = [];
            foreach ($reader->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $fila) {
                    $registros[] = array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $fila->toArray());
                }

                break;
            }
            $reader->close();
        } catch (Throwable) {
            throw new ArchivoDeImportacionInvalido('No se pudo leer el archivo Excel.');
        }

        $columnas = null;
        $filas = [];
        foreach ($registros as $celdas) {
            $normalizadas = array_map(Campos::normalizar(...), $celdas);
            if ($columnas === null) {
                $columnas = $this->columnas($normalizadas);

                continue;
            }
            $nombre = $celdas[$columnas['sector']] ?? '';
            $puntos = $celdas[$columnas['puntos']] ?? '';
            $periodicidad = (int) ($celdas[$columnas['periodicidad']] ?? 0);
            // La primera fila sin sector marca el fin de la tabla (totales).
            if ($nombre === '') {
                if ($filas !== []) {
                    break;
                }

                continue;
            }
            if (! is_numeric($puntos) || $periodicidad < 1 || $periodicidad > 7) {
                continue;
            }
            $dias = [];
            foreach ($columnas['dias'] as $indice => $dia) {
                if (($celdas[$indice] ?? '') !== '') {
                    $dias[] = $dia;
                }
            }
            $lista = $celdas[$columnas['lista']] ?? '';
            $filas[] = [
                'nombre' => $nombre,
                'puntos' => (int) $puntos,
                'periodicidad' => $periodicidad,
                'dias' => Sector::normalizarDias($dias),
                'lista' => str_starts_with($lista, 'http') ? $lista : null,
            ];
        }

        if ($filas === []) {
            throw new ArchivoDeImportacionInvalido('No se encontró la tabla de sectores (columnas «Sector», «N° de puntos» y «Periodicidad por semana»).');
        }

        return $filas;
    }

    /**
     * @param  array<int, string>  $encabezados
     * @return array{sector: int, lista: int, puntos: int, periodicidad: int, dias: array<int, int>}|null
     */
    private function columnas(array $encabezados): ?array
    {
        $sector = array_search('sector', $encabezados, true);
        $puntos = null;
        $periodicidad = null;
        $lista = null;
        $dias = [];
        foreach ($encabezados as $i => $texto) {
            // La primera aparición corresponde al mes más reciente.
            $puntos ??= str_contains($texto, 'de puntos') ? $i : null;
            $periodicidad ??= str_starts_with($texto, 'periodicidad') ? $i : null;
            $lista ??= $texto === 'ubicacion' ? $i : null;
            if (isset(self::DIAS[$texto])) {
                $dias[$i] = self::DIAS[$texto];
            }
        }

        return $sector === false || $puntos === null || $periodicidad === null
            ? null
            : ['sector' => (int) $sector, 'lista' => $lista ?? -1, 'puntos' => $puntos, 'periodicidad' => $periodicidad, 'dias' => $dias];
    }

    /**
     * @return array{nombre: string, descripcion: string|null}
     */
    private function nombreYDescripcion(string $texto): array
    {
        $descripcion = preg_match('/\(([^)]*)\)?/u', $texto, $parentesis) === 1 ? trim($parentesis[1]) : null;
        $nombre = (string) preg_replace('/\([^)]*\)?/u', ' ', $texto);
        $nombre = trim((string) preg_replace(['/\s*,\s*/u', '/\s+/u'], [', ', ' '], $nombre), ' ,');

        return ['nombre' => mb_substr($nombre, 0, 150), 'descripcion' => $descripcion ?: null];
    }
}
