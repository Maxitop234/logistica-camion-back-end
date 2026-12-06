<?php

namespace App\Services\Importaciones;

use Illuminate\Support\Str;

/**
 * Campos que se pueden importar y los nombres de columna que los identifican,
 * sin importar mayúsculas, tildes, puntuación ni orden.
 */
final class Campos
{
    /** @var array<string, array<string, array{etiqueta: string, obligatorio: bool, alias: list<string>}>> */
    public const POR_TIPO = [
        'choferes' => [
            'nombre' => ['etiqueta' => 'Nombre', 'obligatorio' => true, 'alias' => ['nombre', 'nombre completo', 'chofer', 'conductor', 'name', 'full name']],
            'rut' => ['etiqueta' => 'RUT', 'obligatorio' => true, 'alias' => ['rut', 'run', 'rut chofer', 'documento']],
            'email' => ['etiqueta' => 'Correo', 'obligatorio' => true, 'alias' => ['correo', 'email', 'e mail', 'mail', 'correo electronico']],
            'telefono' => ['etiqueta' => 'Teléfono', 'obligatorio' => false, 'alias' => ['telefono', 'fono', 'celular', 'phone', 'movil']],
            'licencia_clase' => ['etiqueta' => 'Clase de licencia', 'obligatorio' => false, 'alias' => ['clase de licencia', 'licencia', 'clase', 'licencia clase', 'tipo de licencia']],
        ],
        'camiones' => [
            'patente' => ['etiqueta' => 'Patente', 'obligatorio' => true, 'alias' => ['patente', 'placa', 'ppu', 'plate', 'matricula']],
            'marca' => ['etiqueta' => 'Marca', 'obligatorio' => true, 'alias' => ['marca', 'brand', 'make']],
            'modelo' => ['etiqueta' => 'Modelo', 'obligatorio' => true, 'alias' => ['modelo', 'model']],
            'anio' => ['etiqueta' => 'Año', 'obligatorio' => true, 'alias' => ['anio', 'ano', 'year', 'ano de fabricacion']],
            'capacidad_kg' => ['etiqueta' => 'Capacidad (kg)', 'obligatorio' => true, 'alias' => ['capacidad kg', 'capacidad', 'carga kg', 'capacidad de carga', 'kg']],
            'rendimiento_km_l' => ['etiqueta' => 'Rendimiento (km/L)', 'obligatorio' => false, 'alias' => ['rendimiento km l', 'rendimiento', 'km l', 'km por litro']],
            'arrendado' => ['etiqueta' => 'Arrendado (sí/no)', 'obligatorio' => false, 'alias' => ['arrendado', 'arrendado si no', 'es arrendado', 'arriendo si no']],
            'arriendo_monto' => ['etiqueta' => 'Monto del arriendo (CLP)', 'obligatorio' => false, 'alias' => ['monto del arriendo clp', 'monto del arriendo', 'monto arriendo', 'costo arriendo diario', 'arriendo diario clp', 'arriendo diario', 'costo de arriendo', 'arriendo', 'valor arriendo']],
            'arriendo_periodo' => ['etiqueta' => 'Periodo del arriendo (día/semana/mes)', 'obligatorio' => false, 'alias' => ['periodo del arriendo', 'periodo del arriendo dia semana mes', 'periodo arriendo', 'periodo de arriendo', 'periodo']],
        ],
        'puntos' => [
            'nombre' => ['etiqueta' => 'Nombre', 'obligatorio' => true, 'alias' => ['nombre', 'title', 'titulo', 'name', 'nombre punto', 'punto']],
            'direccion' => ['etiqueta' => 'Dirección', 'obligatorio' => false, 'alias' => ['direccion', 'address', 'ubicacion', 'calle']],
            'sector' => ['etiqueta' => 'Sector', 'obligatorio' => false, 'alias' => ['sector', 'nombre sector', 'lista', 'zona']],
            'latitud' => ['etiqueta' => 'Latitud', 'obligatorio' => false, 'alias' => ['latitud', 'lat', 'latitude']],
            'longitud' => ['etiqueta' => 'Longitud', 'obligatorio' => false, 'alias' => ['longitud', 'lng', 'lon', 'long', 'longitude']],
            'coordenadas' => ['etiqueta' => 'Coordenadas', 'obligatorio' => false, 'alias' => ['coordenadas', 'coordinates', 'coords', 'geo']],
            'url' => ['etiqueta' => 'Enlace de Google Maps', 'obligatorio' => false, 'alias' => ['url', 'maps url', 'link', 'enlace', 'enlace de google maps', 'google maps']],
            'tipo_punto' => ['etiqueta' => 'Tipo de punto', 'obligatorio' => false, 'alias' => ['tipo punto', 'tipo de punto', 'tipo']],
            'tipo_material' => ['etiqueta' => 'Material', 'obligatorio' => false, 'alias' => ['tipo material', 'material']],
            'nota' => ['etiqueta' => 'Nota', 'obligatorio' => false, 'alias' => ['nota', 'note', 'comment', 'comentario', 'observacion', 'observaciones', 'obs', 'referencia']],
        ],
    ];

    public static function normalizar(string $encabezado): string
    {
        $texto = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($encabezado))));

        // Siglas con puntos: «R.U.N» → «run».
        return preg_match('/^([a-z0-9] )+[a-z0-9]$/', $texto) === 1 ? str_replace(' ', '', $texto) : $texto;
    }

    /**
     * Columna (índice) de cada campo. El mapeo elegido a mano manda; lo demás se
     * detecta por sinónimos, respetando el orden de preferencia de los alias.
     *
     * @param  list<string>  $encabezados
     * @param  array<string, mixed>  $manual  campo => índice de columna, o -1 para no usar
     * @return array<string, int|null>
     */
    public static function mapear(string $tipo, array $encabezados, array $manual = []): array
    {
        $normalizados = array_map(self::normalizar(...), $encabezados);
        $mapeo = [];
        $usadas = [];

        foreach (self::POR_TIPO[$tipo] as $campo => $definicion) {
            if (array_key_exists($campo, $manual)) {
                $indice = (int) $manual[$campo];
                $mapeo[$campo] = isset($encabezados[$indice]) ? $indice : null;
                if ($mapeo[$campo] !== null) {
                    $usadas[$indice] = true;
                }

                continue;
            }
            $mapeo[$campo] = null;
            foreach ($definicion['alias'] as $alias) {
                foreach (array_keys($normalizados, $alias, true) as $indice) {
                    if (! isset($usadas[$indice])) {
                        $mapeo[$campo] = $indice;
                        $usadas[$indice] = true;

                        break 2;
                    }
                }
            }
        }

        return $mapeo;
    }
}
