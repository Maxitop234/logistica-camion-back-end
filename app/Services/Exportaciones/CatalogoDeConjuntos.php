<?php

namespace App\Services\Exportaciones;

use App\Models\Camion;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\DesvioRuta;
use App\Models\LecturaPunto;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Services\Exportaciones\Conjuntos\Camiones;
use App\Services\Exportaciones\Conjuntos\Choferes;
use App\Services\Exportaciones\Conjuntos\Combustible;
use App\Services\Exportaciones\Conjuntos\ConjuntoTabular;
use App\Services\Exportaciones\Conjuntos\Desvios;
use App\Services\Exportaciones\Conjuntos\Lecturas;
use App\Services\Exportaciones\Conjuntos\Paradas;
use App\Services\Exportaciones\Conjuntos\Puntos;
use App\Services\Exportaciones\Conjuntos\Recolecciones;
use App\Services\Exportaciones\Conjuntos\Rutas;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Datos completos que se pueden exportar. Los catálogos (choferes, camiones y
 * puntos) son la foto actual; el resto se limita al período elegido. No se
 * incluyen RUT ni teléfonos.
 */
class CatalogoDeConjuntos
{
    /** @var array<string, string> */
    public const CONJUNTOS = [
        'choferes' => 'Choferes',
        'camiones' => 'Camiones',
        'puntos' => 'Puntos de reciclaje',
        'rutas' => 'Rutas y paradas',
        'recolecciones' => 'Recolecciones',
        'lecturas' => 'Lecturas de sensores',
        'combustible' => 'Cargas de combustible',
        'desvios' => 'Desvíos',
        'contenedores' => 'Contenedores más visitados y que más se llenan',
        'rendimiento_choferes' => 'Rendimiento por chofer',
        'rendimiento_camiones' => 'Rendimiento por camión',
        'kpis' => 'KPI y sus datos',
    ];

    /**
     * Tablas que son listados de registros, con una consulta paginable. Son
     * las que se pueden ver en la sección Reportes del panel.
     *
     * @var array<string, class-string<ConjuntoTabular<*>>>
     */
    public const TABLAS = [
        'choferes' => Choferes::class,
        'camiones' => Camiones::class,
        'puntos' => Puntos::class,
        'rutas' => Rutas::class,
        'paradas' => Paradas::class,
        'recolecciones' => Recolecciones::class,
        'lecturas' => Lecturas::class,
        'combustible' => Combustible::class,
        'desvios' => Desvios::class,
    ];

    /**
     * Tablas de cada conjunto exportable que es un listado. Los demás
     * (contenedores, rendimiento y KPI) se calculan agregando todo el período.
     *
     * @var array<string, list<key-of<self::TABLAS>>>
     */
    public const TABULARES = [
        'choferes' => ['choferes'],
        'camiones' => ['camiones'],
        'puntos' => ['puntos'],
        'rutas' => ['rutas', 'paradas'],
        'recolecciones' => ['recolecciones'],
        'lecturas' => ['lecturas'],
        'combustible' => ['combustible'],
        'desvios' => ['desvios'],
    ];

    /**
     * Tablas del conjunto como consultas, o una lista vacía si el conjunto se
     * calcula agregando.
     *
     * @return list<ConjuntoTabular<*>>
     */
    public function tabulares(string $conjunto): array
    {
        return array_map(
            fn (string $clave): ConjuntoTabular => $this->tablaDeReporte($clave),
            self::TABULARES[$conjunto] ?? [],
        );
    }

    /**
     * @param  key-of<self::TABLAS>  $clave
     * @return ConjuntoTabular<*>
     */
    public function tablaDeReporte(string $clave): ConjuntoTabular
    {
        return app(self::TABLAS[$clave]);
    }

    /**
     * Conjunto exportable al que pertenece la tabla.
     */
    public function conjuntoDeTabla(string $clave): string
    {
        foreach (self::TABULARES as $conjunto => $tablas) {
            if (in_array($clave, $tablas, true)) {
                return $conjunto;
            }
        }

        return $clave;
    }

    /**
     * @param  CarbonImmutable  $inicio  Inicio del primer día (zona de la operación).
     * @param  CarbonImmutable  $fin  Fin del último día (zona de la operación).
     * @return list<Tabla>
     */
    public function tablas(string $conjunto, CarbonImmutable $inicio, CarbonImmutable $fin): array
    {
        if (isset(self::TABULARES[$conjunto])) {
            return array_map(
                static fn (ConjuntoTabular $tabular): Tabla => $tabular->tabla($inicio, $fin),
                $this->tabulares($conjunto),
            );
        }

        return match ($conjunto) {
            'contenedores' => [$this->contenedores($inicio, $fin)],
            'rendimiento_choferes' => [$this->rendimiento($inicio, $fin, porChofer: true)],
            'rendimiento_camiones' => [$this->rendimiento($inicio, $fin, porChofer: false)],
            default => [],
        };
    }

    /**
     * @return Collection<int, Ruta>
     */
    private function rutasDelPeriodo(CarbonImmutable $inicio, CarbonImmutable $fin): Collection
    {
        return Ruta::query()
            ->whereBetween('fecha_programada', [$inicio->format('Y-m-d'), $fin->format('Y-m-d')])
            ->with(['camion', 'chofer', 'paradas.punto.sector'])
            ->orderBy('fecha_programada')->orderBy('id')
            ->get();
    }

    private function contenedores(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        $paradas = $this->rutasDelPeriodo($inicio, $fin)->flatMap(fn (Ruta $r) => $r->paradas)->groupBy('punto_id');
        $lecturas = LecturaPunto::query()
            ->whereBetween('medido_en', [$inicio->utc(), $fin->utc()])
            ->orderBy('medido_en')->orderBy('id')
            ->get(['punto_id', 'porcentaje_llenado'])
            ->groupBy('punto_id');

        $filas = Punto::query()->with('sector')->get()->map(function (Punto $p) use ($paradas, $lecturas): array {
            $visitas = ($paradas->get($p->id) ?? collect())->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO);
            $propias = $lecturas->get($p->id) ?? collect();
            $vecesLleno = 0;
            $anterior = 0;
            foreach ($propias as $lectura) {
                if ($lectura->porcentaje_llenado >= 90 && $anterior < 90) {
                    $vecesLleno++;
                }
                $anterior = $lectura->porcentaje_llenado;
            }
            $promedio = $visitas->whereNotNull('porcentaje_llenado_al_vaciar')->avg('porcentaje_llenado_al_vaciar');

            return [
                $p->nombre,
                $p->sectorResuelto(),
                $visitas->count(),
                $vecesLleno,
                $promedio !== null ? round((float) $promedio, 1) : null,
                $propias->count(),
                $propias->max('porcentaje_llenado'),
            ];
        })->filter(fn (array $f): bool => $f[2] > 0 || $f[5] > 0)
            ->sortBy([fn (array $a, array $b): int => [$b[2], $b[3]] <=> [$a[2], $a[3]]]);

        return $this->tabla('Contenedores', ['Punto', 'Sector', 'Visitas', 'Veces que se llenó', 'Nivel medio al vaciar (%)', 'Lecturas', 'Nivel máximo (%)'], $filas);
    }

    private function rendimiento(CarbonImmutable $inicio, CarbonImmutable $fin, bool $porChofer): Tabla
    {
        $campo = $porChofer ? 'chofer_id' : 'camion_id';
        $rutas = $this->rutasDelPeriodo($inicio, $fin)->where('estado', '!=', Ruta::ESTADO_CANCELADA)->groupBy($campo);
        $cargas = CargaCombustible::query()->whereBetween('cargada_en', [$inicio->utc(), $fin->utc()])->get()->groupBy($campo);
        $desvios = DesvioRuta::query()->whereBetween('inicio_en', [$inicio->utc(), $fin->utc()])->get()->groupBy($campo);

        $sujetos = $porChofer
            ? Chofer::query()->orderBy('id')->get()->mapWithKeys(fn (Chofer $c): array => [$c->id => $c->nombre_cifrado])
            : Camion::query()->orderBy('patente')->get()->mapWithKeys(fn (Camion $c): array => [$c->id => $c->patente]);

        $filas = $sujetos->map(function (string $nombre, int $id) use ($rutas, $cargas, $desvios): array {
            $propias = $rutas->get($id) ?? collect();
            $paradas = $propias->flatMap(fn (Ruta $r) => $r->paradas);
            $horas = $propias->sum(fn (Ruta $r): float => $r->hora_inicio_real && $r->hora_termino_real
                ? $r->hora_inicio_real->diffInMinutes($r->hora_termino_real) / 60
                : 0.0);
            $km = (float) $propias->sum('distancia_real_km');
            $litros = (float) ($cargas->get($id)?->sum('litros') ?? 0);

            return [
                $nombre,
                $propias->count(),
                $propias->where('estado', Ruta::ESTADO_COMPLETADA)->count(),
                $paradas->count(),
                $paradas->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO)->count(),
                $paradas->where('estado_parada', RutaPunto::ESTADO_OMITIDO)->count(),
                round($km, 2),
                round($horas, 2),
                round($litros, 2),
                (int) ($cargas->get($id)?->sum('monto') ?? 0),
                $km > 0 && $litros > 0 ? round($km / $litros, 2) : null,
                $desvios->get($id)?->count() ?? 0,
            ];
        });

        $sujeto = $porChofer ? 'Chofer' : 'Camión';

        return $this->tabla("Rendimiento por {$sujeto}", [$sujeto, 'Rutas', 'Completadas', 'Paradas', 'Recolectadas', 'Omitidas', 'Km reales', 'Horas en ruta', 'Litros cargados', 'Gasto combustible (CLP)', 'Rendimiento (km/L)', 'Desvíos'], $filas);
    }

    /**
     * @param  list<string>  $columnas
     * @param  Collection<array-key, mixed>  $filas
     */
    private function tabla(string $nombre, array $columnas, Collection $filas): Tabla
    {
        return new Tabla($nombre, $columnas, array_values($filas->values()->all()));
    }
}
