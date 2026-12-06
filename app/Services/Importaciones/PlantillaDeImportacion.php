<?php

namespace App\Services\Importaciones;

use App\Models\Chofer;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Planilla vacía para importar choferes, camiones o puntos. La primera hoja
 * trae solo los encabezados (los que la importación reconoce sola) y la
 * segunda explica cada columna. No incluye filas de ejemplo: nada de datos
 * inventados.
 */
class PlantillaDeImportacion
{
    /**
     * Cómo llenar cada columna, según las reglas de {@see ImportadorDeArchivos}.
     *
     * @var array<string, array<string, string>>
     */
    private const NOTAS = [
        'choferes' => [
            'nombre' => 'Nombre completo.',
            'rut' => 'Con dígito verificador, con o sin puntos y guion (12.345.678-5 o 123456785).',
            'email' => 'Será su usuario para entrar a la app. No puede repetirse.',
            'telefono' => 'Hasta 20 caracteres.',
            'licencia_clase' => 'Vacío o «Pendiente» si aún no la registra.',
        ],
        'camiones' => [
            'patente' => 'Hasta 10 caracteres. No puede repetirse.',
            'marca' => '',
            'modelo' => '',
            'anio' => 'Año de fabricación (desde 1980).',
            'capacidad_kg' => 'Número mayor a 0.',
            'rendimiento_km_l' => 'Entre 0 y 50. Vacío si no se conoce.',
            'arrendado' => 'Sí o no. Vacío = sí.',
            'arriendo_monto' => 'Monto en pesos por el periodo indicado.',
            'arriendo_periodo' => 'Día, semana o mes. Vacío = día.',
        ],
        'puntos' => [
            'nombre' => 'Si falta, se usa la dirección.',
            'direccion' => '',
            'sector' => 'Si no existe, se crea sin días de recolección. Vacío = el sector elegido al importar.',
            'latitud' => 'En grados decimales.',
            'longitud' => 'En grados decimales.',
            'coordenadas' => 'Latitud y longitud juntas, separadas por coma. Alternativa a las dos columnas anteriores.',
            'url' => 'Enlace de Google Maps con la ubicación. Alternativa a las coordenadas.',
            'tipo_punto' => 'Condominio o calle. Vacío = se deduce del nombre.',
            'tipo_material' => '',
            'nota' => '',
        ],
    ];

    /**
     * @param  key-of<Campos::POR_TIPO>  $tipo
     */
    public function generar(string $tipo): string
    {
        $ruta = (string) tempnam(sys_get_temp_dir(), 'pla');
        $negrita = new Style(fontBold: true);
        $campos = Campos::POR_TIPO[$tipo];

        $writer = new Writer;
        $writer->openToFile($ruta);

        // La importación lee la primera hoja: solo encabezados.
        $datos = $writer->getCurrentSheet();
        $datos->setName(ucfirst($tipo));
        $datos->setSheetView(new SheetView(freezeRow: 2));
        $datos->setColumnWidthForRange(24, 1, count($campos));
        $writer->addRow(new Row(array_values(array_map(
            static fn (array $campo): StringCell => new StringCell($campo['etiqueta'], $negrita),
            $campos,
        ))));

        $ayuda = $writer->addNewSheetAndMakeItCurrent();
        $ayuda->setName('Instrucciones');
        $ayuda->setColumnWidth(36, 1);
        $ayuda->setColumnWidth(14, 2);
        $ayuda->setColumnWidth(90, 3);
        $writer->addRow(new Row([new StringCell("EcoRuta Temuco · Plantilla de importación de {$tipo}", $negrita)]));
        $writer->addRow(new Row([new StringCell('Completa la primera hoja desde la fila 2, una fila por registro. Hasta '.LectorDePlanilla::MAX_FILAS.' filas y 5 MB. Antes de guardar se muestra una vista previa con los errores de cada fila.')]));
        if ($tipo === 'puntos') {
            $writer->addRow(new Row([new StringCell('Ubicación: latitud y longitud, coordenadas o enlace de Google Maps. Sin ninguna, el punto queda «Sin ubicación» para ubicarlo después en el mapa.')]));
        }
        if ($tipo === 'choferes') {
            $writer->addRow(new Row([new StringCell('Clases de licencia válidas: '.implode(', ', Chofer::CLASES_LICENCIA).'. Cada chofer recibe una contraseña temporal que debe cambiar al entrar.')]));
        }
        $writer->addRow(new Row([new StringCell('')]));
        $writer->addRow(new Row([new StringCell('Columna', $negrita), new StringCell('Obligatoria', $negrita), new StringCell('Cómo llenarla', $negrita)]));
        foreach ($campos as $clave => $campo) {
            $writer->addRow(new Row([
                new StringCell($campo['etiqueta']),
                new StringCell($campo['obligatorio'] ? 'Sí' : 'No'),
                new StringCell(self::NOTAS[$tipo][$clave] ?? ''),
            ]));
        }

        $writer->close();
        $contenido = (string) file_get_contents($ruta);
        unlink($ruta);

        return $contenido;
    }
}
