<?php

namespace App\Services\Importaciones;

use App\Services\Puntos\ArchivoDeImportacionInvalido;
use DateTimeInterface;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/**
 * Lee la primera hoja de un `.xlsx` o un `.csv` (coma o punto y coma, UTF-8 o
 * Windows-1252). La primera fila con datos son los encabezados.
 */
class LectorDePlanilla
{
    public const MAX_FILAS = 3000;

    /**
     * @return array{encabezados: list<string>, filas: list<array{linea: int, celdas: list<string>}>}
     *
     * @throws ArchivoDeImportacionInvalido
     */
    public function leer(string $ruta, string $extension): array
    {
        $registros = mb_strtolower($extension) === 'xlsx' ? $this->xlsx($ruta) : $this->csv($ruta);

        $encabezados = null;
        $filas = [];
        foreach ($registros as $linea => $celdas) {
            $celdas = array_map(static fn (string $c): string => trim($c), $celdas);
            if (implode('', $celdas) === '') {
                continue;
            }
            if ($encabezados === null) {
                $encabezados = $celdas;

                continue;
            }
            if (count($filas) >= self::MAX_FILAS) {
                throw new ArchivoDeImportacionInvalido('El archivo tiene más de '.self::MAX_FILAS.' filas: divídelo en partes.');
            }
            $filas[] = ['linea' => $linea, 'celdas' => $celdas];
        }

        if ($encabezados === null) {
            throw new ArchivoDeImportacionInvalido('El archivo está vacío.');
        }

        return ['encabezados' => $encabezados, 'filas' => $filas];
    }

    /**
     * @return iterable<int, list<string>>
     */
    private function csv(string $ruta): iterable
    {
        $contenido = (string) file_get_contents($ruta);
        if (str_starts_with($contenido, "\u{FEFF}")) {
            $contenido = substr($contenido, 3);
        }
        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }

        $primera = strtok($contenido, "\n") ?: '';
        $separador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';

        $flujo = fopen('php://temp', 'r+');
        if ($flujo === false) {
            throw new ArchivoDeImportacionInvalido('No se pudo leer el archivo.');
        }
        fwrite($flujo, $contenido);
        rewind($flujo);

        $linea = 0;
        while (($registro = fgetcsv($flujo, null, $separador, '"', '')) !== false) {
            yield ++$linea => array_map(static fn (?string $v): string => (string) $v, $registro);
        }
        fclose($flujo);
    }

    /**
     * @return array<int, list<string>>
     */
    private function xlsx(string $ruta): array
    {
        $registros = [];
        try {
            $reader = new Reader;
            $reader->open($ruta);
            foreach ($reader->getSheetIterator() as $hoja) {
                $linea = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $registros[++$linea] = array_values(array_map($this->texto(...), $fila->toArray()));
                    if ($linea > self::MAX_FILAS + 50) {
                        break;
                    }
                }

                break;
            }
            $reader->close();
        } catch (Throwable) {
            throw new ArchivoDeImportacionInvalido('No se pudo leer el archivo Excel. Verifica que sea un .xlsx válido.');
        }

        return $registros;
    }

    private function texto(mixed $valor): string
    {
        return match (true) {
            $valor instanceof DateTimeInterface => $valor->format('Y-m-d'),
            is_bool($valor) => $valor ? 'si' : 'no',
            is_scalar($valor) => (string) $valor,
            default => '',
        };
    }
}
