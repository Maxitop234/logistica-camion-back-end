<?php

namespace App\Services\Importaciones;

use App\Enums\PeriodoDeArriendo;
use App\Enums\TipoPunto;
use App\Http\Requests\Punto\StorePuntoRequest;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\PuntoPorUbicar;
use App\Models\Sector;
use App\Models\User;
use App\Services\Cuentas\GestorDeCuentas;
use App\Services\Demo\PuntosRealesEnDemo;
use App\Services\NominatimGeocoderService;
use App\Services\Puntos\ExtractorDeCoordenadas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Importación desde el panel en dos pasos: la vista previa analiza el archivo
 * sin guardar nada y la confirmación vuelve a analizarlo y guarda solo las
 * filas válidas. Nunca se inventan datos: lo que falta queda vacío, con error
 * o «Sin ubicación».
 *
 * Estados de una fila: `valida`, `sin_ubicacion` (solo puntos), `duplicada` y
 * `error`.
 */
class ImportadorDeArchivos
{
    /** Consultas a Nominatim por confirmación (1 por segundo). */
    public const MAX_GEOCODIFICACIONES = 20;

    public function __construct(
        private readonly LectorDePlanilla $lector,
        private readonly ExtractorDeCoordenadas $extractor,
        private readonly NominatimGeocoderService $geocodificador,
        private readonly GestorDeCuentas $cuentas,
        private readonly PuntosRealesEnDemo $puntosEnDemo,
    ) {}

    /**
     * @param  array<string, mixed>  $mapeoManual
     * @return array{columnas: list<string>, campos: list<array{clave: string, etiqueta: string, obligatorio: bool, columna: int|null}>, filas: list<array<string, mixed>>, resumen: array<string, int>, sectores_nuevos: list<string>}
     */
    public function analizar(string $tipo, string $ruta, string $nombreArchivo, array $mapeoManual = [], ?string $sectorPorDefecto = null): array
    {
        $planilla = $this->lector->leer($ruta, pathinfo($nombreArchivo, PATHINFO_EXTENSION));
        $mapeo = Campos::mapear($tipo, $planilla['encabezados'], $mapeoManual);

        $filas = [];
        foreach ($planilla['filas'] as ['linea' => $linea, 'celdas' => $celdas]) {
            $valores = [];
            foreach ($mapeo as $campo => $indice) {
                $valores[$campo] = $indice === null ? '' : ($celdas[$indice] ?? '');
            }
            $filas[] = ['linea' => $linea, 'valores' => $valores];
        }

        $analizadas = match ($tipo) {
            'choferes' => $this->analizarChoferes($filas),
            'camiones' => $this->analizarCamiones($filas),
            default => $this->analizarPuntos($filas, $this->sectorPorDefecto($sectorPorDefecto, $nombreArchivo, $mapeo)),
        };

        $resumen = ['validas' => 0, 'sin_ubicacion' => 0, 'duplicadas' => 0, 'errores' => 0];
        foreach ($analizadas as $fila) {
            $resumen[match ($fila['estado']) {
                'valida' => 'validas',
                'sin_ubicacion' => 'sin_ubicacion',
                'duplicada' => 'duplicadas',
                default => 'errores',
            }]++;
        }

        $campos = [];
        foreach (Campos::POR_TIPO[$tipo] as $clave => $definicion) {
            $campos[] = ['clave' => $clave, 'etiqueta' => $definicion['etiqueta'], 'obligatorio' => $definicion['obligatorio'], 'columna' => $mapeo[$clave]];
        }

        $nuevos = array_values(array_unique(array_filter(array_map(
            static fn (array $f): ?string => $f['estado'] !== 'error' && ($f['datos']['sector_nuevo'] ?? false) ? $f['datos']['sector'] : null,
            $analizadas,
        ))));

        return [
            'columnas' => $planilla['encabezados'],
            'campos' => $campos,
            'filas' => $analizadas,
            'resumen' => $resumen,
            'sectores_nuevos' => $nuevos,
        ];
    }

    /**
     * @param  array<string, mixed>  $mapeoManual
     * @return array{creados: int, sin_ubicacion: int, geocodificados: int, omitidos: int, credenciales: list<array{nombre: string, email: string, password: string}>}
     */
    public function confirmar(string $tipo, string $ruta, string $nombreArchivo, array $mapeoManual = [], ?string $sectorPorDefecto = null, bool $geocodificar = false): array
    {
        $filas = $this->analizar($tipo, $ruta, $nombreArchivo, $mapeoManual, $sectorPorDefecto)['filas'];
        $guardables = array_values(array_filter($filas, static fn (array $f): bool => in_array($f['estado'], ['valida', 'sin_ubicacion'], true)));
        $resultado = [
            'creados' => 0,
            'sin_ubicacion' => 0,
            'geocodificados' => 0,
            'omitidos' => count($filas) - count($guardables),
        ];

        // Las consultas externas van fuera de la transacción.
        if ($tipo === 'puntos' && $geocodificar) {
            $resultado['geocodificados'] = $this->geocodificar($guardables);
        }

        $credenciales = [];
        DB::transaction(function () use ($tipo, $guardables, &$resultado, &$credenciales): void {
            foreach ($guardables as $fila) {
                if ($tipo === 'choferes') {
                    $credenciales[] = $this->crearChofer($fila['datos']);
                    $resultado['creados']++;
                } elseif ($tipo === 'camiones') {
                    Camion::create($fila['datos']);
                    $resultado['creados']++;
                } else {
                    $resultado[$this->crearPunto($fila)]++;
                }
            }
        });

        if ($tipo === 'puntos' && $resultado['creados'] > 0) {
            $this->puntosEnDemo->aplicar();
        }

        return [...$resultado, 'credenciales' => $credenciales];
    }

    /**
     * @param  list<array{linea: int, valores: array<string, string>}>  $filas
     * @return list<array<string, mixed>>
     */
    private function analizarChoferes(array $filas): array
    {
        $ruts = Chofer::query()->pluck('rut_hash')->flip();
        $correos = User::query()->pluck('email')->map(fn (string $e): string => mb_strtolower($e))->flip();
        $vistos = [];
        $resultado = [];

        foreach ($filas as ['linea' => $linea, 'valores' => $v]) {
            $errores = [];
            $email = mb_strtolower($v['email']);
            $clase = strtoupper(trim(str_ireplace('clase', '', $v['licencia_clase'])));
            if ($v['nombre'] === '' || mb_strlen($v['nombre']) > 255) {
                $errores[] = 'Falta el nombre o es demasiado largo.';
            }
            if (! Chofer::rutEsValido($v['rut'])) {
                $errores[] = 'El RUT no es válido.';
            }
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                $errores[] = 'El correo no es válido.';
            }
            if (mb_strlen($v['telefono']) > 20) {
                $errores[] = 'El teléfono es demasiado largo.';
            }
            if ($clase === 'PENDIENTE') {
                $clase = '';
            }
            if ($clase !== '' && ! in_array($clase, Chofer::CLASES_LICENCIA, true)) {
                $errores[] = "La clase de licencia «{$clase}» no existe.";
            }

            $datos = [
                'nombre' => $v['nombre'],
                'rut' => $v['rut'],
                'email' => $email,
                'telefono' => $v['telefono'] !== '' ? $v['telefono'] : null,
                'licencia_clase' => $clase !== '' ? $clase : null,
            ];
            $estado = $errores === [] ? 'valida' : 'error';
            if ($estado === 'valida') {
                $hash = Chofer::hashRut($v['rut']);
                if ($ruts->has($hash) || $correos->has($email) || isset($vistos[$hash]) || isset($vistos[$email])) {
                    $estado = 'duplicada';
                    $errores[] = 'Ya hay un chofer con ese RUT o correo.';
                }
                $vistos[$hash] = $vistos[$email] = true;
            }
            $resultado[] = ['linea' => $linea, 'estado' => $estado, 'datos' => $datos, 'mensajes' => $errores];
        }

        return $resultado;
    }

    /**
     * @param  list<array{linea: int, valores: array<string, string>}>  $filas
     * @return list<array<string, mixed>>
     */
    private function analizarCamiones(array $filas): array
    {
        $patentes = Camion::query()->pluck('patente')->map(fn (string $p): string => $this->clavePatente($p))->flip();
        $resultado = [];

        foreach ($filas as ['linea' => $linea, 'valores' => $v]) {
            $errores = [];
            $patente = strtoupper(trim($v['patente']));
            $anio = ctype_digit($v['anio']) ? (int) $v['anio'] : null;
            $capacidad = $this->numero($v['capacidad_kg']);
            $rendimiento = $v['rendimiento_km_l'] === '' ? null : $this->numero($v['rendimiento_km_l']);
            $monto = $v['arriendo_monto'] === '' ? null : $this->numero(str_replace('$', '', $v['arriendo_monto']));
            $periodo = match (Campos::normalizar($v['arriendo_periodo'])) {
                '', 'dia', 'diario' => PeriodoDeArriendo::Dia,
                'semana', 'semanal' => PeriodoDeArriendo::Semana,
                'mes', 'mensual' => PeriodoDeArriendo::Mes,
                default => null,
            };
            $arrendado = match (Campos::normalizar($v['arrendado'])) {
                '', 'si', 's', '1', 'true', 'arrendado', 'verdadero' => true,
                'no', 'n', '0', 'false', 'propio', 'falso' => false,
                default => null,
            };

            if ($patente === '' || mb_strlen($patente) > 10) {
                $errores[] = 'La patente falta o es demasiado larga.';
            }
            if ($v['marca'] === '' || $v['modelo'] === '' || mb_strlen($v['marca']) > 255 || mb_strlen($v['modelo']) > 255) {
                $errores[] = 'Faltan la marca o el modelo.';
            }
            if ($anio === null || $anio < 1980 || $anio > now()->year + 1) {
                $errores[] = 'El año no es válido.';
            }
            if ($capacidad === null || $capacidad <= 0 || $capacidad > 999999) {
                $errores[] = 'La capacidad debe ser un número mayor a 0.';
            }
            if ($v['rendimiento_km_l'] !== '' && ($rendimiento === null || $rendimiento <= 0 || $rendimiento > 50)) {
                $errores[] = 'El rendimiento debe estar entre 0 y 50 km/L.';
            }
            if ($v['arriendo_monto'] !== '' && ($monto === null || $monto < 0 || $monto > 100_000_000)) {
                $errores[] = 'El monto del arriendo no es válido.';
            }
            if ($periodo === null) {
                $errores[] = 'En el periodo del arriendo usa día, semana o mes.';
            }
            if ($arrendado === null) {
                $errores[] = 'En «Arrendado» usa sí o no.';
            }

            $datos = [
                'patente' => $patente,
                'marca' => $v['marca'],
                'modelo' => $v['modelo'],
                'anio' => $anio,
                'capacidad_kg' => $capacidad,
                'rendimiento_km_l' => $rendimiento,
                'arrendado' => $arrendado ?? true,
                'arriendo_monto' => $arrendado && $monto !== null ? (int) round($monto) : null,
                'arriendo_periodo' => ($periodo ?? PeriodoDeArriendo::Dia)->value,
            ];
            $estado = $errores === [] ? 'valida' : 'error';
            if ($estado === 'valida') {
                $clave = $this->clavePatente($patente);
                if ($patentes->has($clave)) {
                    $estado = 'duplicada';
                    $errores[] = 'Ya existe un camión con esa patente.';
                }
                $patentes->put($clave, true);
            }
            $resultado[] = ['linea' => $linea, 'estado' => $estado, 'datos' => $datos, 'mensajes' => $errores];
        }

        return $resultado;
    }

    /**
     * Si no hay columna de sector, el nombre del archivo es el de la lista
     * (Google Takeout guarda un CSV por lista).
     *
     * @param  array<string, int|null>  $mapeo
     */
    private function sectorPorDefecto(?string $indicado, string $nombreArchivo, array $mapeo): string
    {
        if ($indicado !== null && trim($indicado) !== '') {
            return mb_substr(trim($indicado), 0, 150);
        }

        return $mapeo['sector'] === null ? mb_substr(trim(pathinfo($nombreArchivo, PATHINFO_FILENAME)), 0, 150) : '';
    }

    /**
     * @param  list<array{linea: int, valores: array<string, string>}>  $filas
     * @return list<array<string, mixed>>
     */
    private function analizarPuntos(array $filas, string $sectorPorDefecto): array
    {
        $sectores = Sector::query()->get()->keyBy(fn (Sector $s): string => Sector::claveDeNombre($s->nombre));
        $existentes = Punto::query()->withoutEagerLoads()->get(['id', 'sector_id', 'latitud', 'longitud', 'codigo_externo']);
        $codigos = $existentes->pluck('codigo_externo')
            ->merge(PuntoPorUbicar::query()->pluck('codigo_externo'))
            ->filter()
            ->flip();
        /** @var array<string, list<array{latitud: float, longitud: float}|null>> $vistos */
        $vistos = [];
        $resultado = [];

        foreach ($filas as ['linea' => $linea, 'valores' => $v]) {
            $mensajes = [];
            $nombreSector = $v['sector'] !== '' ? $v['sector'] : $sectorPorDefecto;
            $sector = $nombreSector === '' ? null : $sectores->get(Sector::claveDeNombre($nombreSector));

            [$ubicacion, $problema] = $this->ubicacion($v);
            if ($problema !== null) {
                $mensajes[] = $problema;
            }

            $nombre = $v['nombre'];
            if ($nombre === '' || $this->extractor->extraer($nombre) !== null) {
                $nombre = trim(explode(',', $v['direccion'])[0]);
                if ($nombre === '' && $ubicacion !== null) {
                    $nombre = sprintf('Punto %.5f, %.5f', $ubicacion['latitud'], $ubicacion['longitud']);
                }
            }
            $nombre = mb_substr($nombre, 0, 255);

            $tipo = Campos::normalizar($v['tipo_punto']);
            $tipo = in_array($tipo, TipoPunto::valores(), true)
                ? $tipo
                : (preg_match('/\b(condominio|edificio)\b/', Campos::normalizar($v['tipo_punto'].' '.$nombre)) === 1 ? TipoPunto::Condominio->value : TipoPunto::Calle->value);
            $material = Campos::normalizar($v['tipo_material']);

            $datos = [
                'nombre' => $nombre,
                'direccion' => mb_substr($v['direccion'], 0, 255),
                'sector' => $sector !== null ? $sector->nombre : ($nombreSector !== '' ? $nombreSector : null),
                'sector_id' => $sector?->id,
                'sector_nuevo' => $sector === null && $nombreSector !== '',
                'tipo_punto' => $tipo,
                'tipo_material' => in_array($material, StorePuntoRequest::TIPOS_MATERIAL, true) ? $material : null,
                'nota' => $v['nota'] !== '' ? mb_substr($v['nota'], 0, 1000) : null,
                'url' => str_starts_with($v['url'], 'http') ? mb_substr($v['url'], 0, 2000) : null,
                'latitud' => $ubicacion['latitud'] ?? null,
                'longitud' => $ubicacion['longitud'] ?? null,
                'geocodificado' => false,
            ];

            if ($nombre === '') {
                $mensajes[] = 'Falta el nombre del punto.';
                $resultado[] = ['linea' => $linea, 'estado' => 'error', 'datos' => $datos, 'mensajes' => $mensajes];

                continue;
            }
            if ($problema !== null) {
                $resultado[] = ['linea' => $linea, 'estado' => 'error', 'datos' => $datos, 'mensajes' => $mensajes];

                continue;
            }

            $base = implode('|', [
                Sector::claveDeNombre($nombreSector),
                Campos::normalizar($v['nombre']),
                Campos::normalizar($v['direccion']),
                $ubicacion === null ? Str::lower($v['url']) : '',
            ]);
            $estado = $ubicacion === null ? 'sin_ubicacion' : 'valida';
            $repetida = false;
            foreach ($vistos[$base] ?? [] as $anterior) {
                $repetida = $repetida || $anterior === null || $ubicacion === null || $this->metros($anterior, $ubicacion) <= 10;
            }
            $aparicion = count($vistos[$base] ?? []) + 1;
            $vistos[$base][] = $ubicacion;
            $datos['codigo_externo'] = hash('sha256', $aparicion > 1 ? "{$base}#{$aparicion}" : $base);

            if ($repetida || $codigos->has($datos['codigo_externo']) || ($ubicacion !== null && $this->hayPuntoCerca($existentes, $sector?->id, $ubicacion))) {
                $estado = 'duplicada';
                $mensajes[] = 'Ya existe este punto (o se repite en el archivo).';
            } elseif ($estado === 'sin_ubicacion') {
                $mensajes[] = 'Sin ubicación: ubícalo en el mapa después de importar.';
            }

            $resultado[] = ['linea' => $linea, 'estado' => $estado, 'datos' => $datos, 'mensajes' => $mensajes];
        }

        return $resultado;
    }

    /**
     * Coordenadas desde las columnas, la URL de Google Maps o el nombre.
     *
     * @param  array<string, string>  $v
     * @return array{0: array{latitud: float, longitud: float}|null, 1: string|null}
     */
    private function ubicacion(array $v): array
    {
        $texto = null;
        $ubicacion = null;
        if ($v['latitud'] !== '' || $v['longitud'] !== '') {
            $texto = "{$v['latitud']}, {$v['longitud']}";
            $ubicacion = $this->extractor->extraerDeColumnas(str_replace(',', '.', $v['latitud']), str_replace(',', '.', $v['longitud']));
        } elseif ($v['coordenadas'] !== '') {
            $texto = $v['coordenadas'];
            $ubicacion = $this->extractor->extraer($texto);
        } else {
            $ubicacion = $this->extractor->desdeUrl($v['url']) ?? $this->extractor->extraer($v['nombre']);
        }

        if ($ubicacion === null) {
            return [null, $texto === null ? null : "Las coordenadas «{$texto}» no son válidas."];
        }
        if (! $this->dentroDeLaZona($ubicacion)) {
            return [null, 'La ubicación está fuera de Temuco y Padre Las Casas.'];
        }

        return [$ubicacion, null];
    }

    /**
     * @param  array{latitud: float, longitud: float}  $u
     */
    private function dentroDeLaZona(array $u): bool
    {
        return $u['latitud'] >= (float) config('ecoruta.zona.latitud_min')
            && $u['latitud'] <= (float) config('ecoruta.zona.latitud_max')
            && $u['longitud'] >= (float) config('ecoruta.zona.longitud_min')
            && $u['longitud'] <= (float) config('ecoruta.zona.longitud_max');
    }

    /**
     * @param  Collection<int, Punto>  $existentes
     * @param  array{latitud: float, longitud: float}  $u
     */
    private function hayPuntoCerca(Collection $existentes, ?int $sectorId, array $u): bool
    {
        return $existentes->contains(fn (Punto $p): bool => $p->sector_id === $sectorId
            && $this->metros(['latitud' => (float) $p->latitud, 'longitud' => (float) $p->longitud], $u) <= 10);
    }

    /**
     * @param  array{latitud: float, longitud: float}  $a
     * @param  array{latitud: float, longitud: float}  $b
     */
    private function metros(array $a, array $b): float
    {
        $porGrado = 111_320.0;
        $dx = ($b['longitud'] - $a['longitud']) * $porGrado * cos(deg2rad(($a['latitud'] + $b['latitud']) / 2));
        $dy = ($b['latitud'] - $a['latitud']) * $porGrado;

        return sqrt($dx * $dx + $dy * $dy);
    }

    /**
     * Busca en Nominatim las filas sin ubicación (limitado a la zona y marcadas
     * para revisión).
     *
     * @param  list<array<string, mixed>>  $filas
     */
    private function geocodificar(array &$filas): int
    {
        $consultas = 0;
        $encontrados = 0;
        foreach ($filas as &$fila) {
            if ($fila['estado'] !== 'sin_ubicacion' || $consultas >= self::MAX_GEOCODIFICACIONES) {
                continue;
            }
            $direccion = $fila['datos']['direccion'] !== '' ? $fila['datos']['direccion'] : $fila['datos']['nombre'];
            $texto = Campos::normalizar($direccion);
            if (! str_contains($texto, 'temuco') && ! str_contains($texto, 'padre las casas')) {
                $direccion .= ', Temuco';
            }
            if ($consultas++ > 0 && ! app()->runningUnitTests()) {
                usleep(1_050_000);
            }
            $resultado = $this->geocodificador->buscar("{$direccion}, Araucanía, Chile");
            if ($resultado === null) {
                continue;
            }
            $ubicacion = ['latitud' => (float) $resultado['latitud'], 'longitud' => (float) $resultado['longitud']];
            if (! $this->dentroDeLaZona($ubicacion)) {
                continue;
            }
            $fila['estado'] = 'valida';
            $fila['datos'] = [...$fila['datos'], ...$ubicacion, 'geocodificado' => true];
            $encontrados++;
        }
        unset($fila);

        return $encontrados;
    }

    /**
     * @param  array<string, mixed>  $fila
     * @return 'creados'|'sin_ubicacion'
     */
    private function crearPunto(array $fila): string
    {
        $d = $fila['datos'];
        $sectorId = $d['sector_id'] ?? ($d['sector'] !== null ? $this->sectorNuevo($d['sector'])->id : null);

        if ($fila['estado'] === 'sin_ubicacion') {
            PuntoPorUbicar::create([
                'nombre' => $d['nombre'],
                'direccion' => $d['direccion'] !== '' ? $d['direccion'] : null,
                'sector_id' => $sectorId,
                'tipo_punto' => $d['tipo_punto'],
                'tipo_material' => $d['tipo_material'],
                'nota' => $d['nota'],
                'url' => $d['url'],
                'codigo_externo' => $d['codigo_externo'],
            ]);

            return 'sin_ubicacion';
        }

        Punto::create([
            'nombre' => $d['nombre'],
            'nombre_automatico' => false,
            'direccion' => $d['direccion'] !== '' ? $d['direccion'] : sprintf('%.7f, %.7f', $d['latitud'], $d['longitud']),
            'tipo_punto' => $d['tipo_punto'],
            'sector_id' => $sectorId,
            'tipo_material' => $d['tipo_material'],
            'nota' => $d['nota'],
            'latitud' => number_format($d['latitud'], 7, '.', ''),
            'longitud' => number_format($d['longitud'], 7, '.', ''),
            'fuente_ubicacion' => $d['geocodificado'] ? Punto::FUENTE_GEOCODIFICADA : Punto::FUENTE_COORDENADAS,
            'requiere_revision' => $d['geocodificado'] || $sectorId === null,
            'codigo_externo' => $d['codigo_externo'],
            'activo' => true,
        ]);

        return 'creados';
    }

    /**
     * Sector que aún no existe: se crea sin días de recolección (los define el
     * administrador; no se inventan).
     */
    private function sectorNuevo(string $nombre): Sector
    {
        $clave = Sector::claveDeNombre($nombre);

        return Sector::query()->get()->first(fn (Sector $s): bool => Sector::claveDeNombre($s->nombre) === $clave)
            ?? Sector::create(['nombre' => $nombre, 'dias_recoleccion' => [], 'periodicidad_semanal' => 1, 'activo' => true]);
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array{nombre: string, email: string, password: string}
     */
    private function crearChofer(array $d): array
    {
        $password = $this->cuentas->generarPassword();
        $user = User::create([
            'name' => 'Chofer',
            'email' => $d['email'],
            'password' => $password,
            'role' => 'chofer',
            'debe_cambiar_password' => true,
            'password_cambiada_en' => now(),
        ]);
        $user->chofer()->create([
            'nombre_cifrado' => $d['nombre'],
            'rut_hash' => Chofer::hashRut($d['rut']),
            'licencia_clase' => $d['licencia_clase'],
            'telefono_cifrado' => $d['telefono'],
        ]);

        return ['nombre' => $d['nombre'], 'email' => $d['email'], 'password' => $password];
    }

    private function clavePatente(string $patente): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $patente));
    }

    /**
     * Número escrito en formato chileno o internacional (`5.500`, `5500,5`, `4.5`).
     */
    private function numero(string $texto): ?float
    {
        $texto = str_replace(' ', '', $texto);
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $texto) === 1) {
            $texto = str_replace('.', '', $texto);
        }
        $texto = str_replace(',', '.', $texto);

        return is_numeric($texto) ? (float) $texto : null;
    }
}
