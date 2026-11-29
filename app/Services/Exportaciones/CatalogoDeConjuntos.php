<?php

namespace App\Services\Exportaciones;

use App\Enums\PeriodoDeArriendo;
use App\Models\Camion;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\DesvioRuta;
use App\Models\LecturaPunto;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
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
     * @param  CarbonImmutable  $inicio  Inicio del primer día (zona de la operación).
     * @param  CarbonImmutable  $fin  Fin del último día (zona de la operación).
     * @return list<Tabla>
     */
    public function tablas(string $conjunto, CarbonImmutable $inicio, CarbonImmutable $fin): array
    {
        return match ($conjunto) {
            'choferes' => [$this->choferes()],
            'camiones' => [$this->camiones()],
            'puntos' => [$this->puntos()],
            'rutas' => $this->rutasYParadas($inicio, $fin),
            'recolecciones' => [$this->recolecciones($inicio, $fin)],
            'lecturas' => [$this->lecturas($inicio, $fin)],
            'combustible' => [$this->combustible($inicio, $fin)],
            'desvios' => [$this->desvios($inicio, $fin)],
            'contenedores' => [$this->contenedores($inicio, $fin)],
            'rendimiento_choferes' => [$this->rendimiento($inicio, $fin, porChofer: true)],
            'rendimiento_camiones' => [$this->rendimiento($inicio, $fin, porChofer: false)],
            default => [],
        };
    }

    private function choferes(): Tabla
    {
        $filas = Chofer::query()->with(['user', 'camionActual'])->orderBy('id')->get()
            ->map(fn (Chofer $c): array => [
                $c->id,
                $c->nombre_cifrado,
                $c->user->email,
                $c->licencia_clase ?? 'Pendiente',
                $c->licencia_estado,
                (bool) $c->user->is_active,
                (bool) $c->disponible,
                $c->camionActual?->patente,
                Fecha::hora($c->desactivado_en),
                $c->motivo_desactivacion,
                Fecha::hora($c->created_at),
            ]);

        return $this->tabla('Choferes', ['ID', 'Nombre', 'Correo', 'Clase de licencia', 'Estado de licencia', 'Cuenta activa', 'Disponible', 'Camión asignado', 'Desactivado el', 'Motivo de desactivación', 'Creado el'], $filas);
    }

    private function camiones(): Tabla
    {
        $filas = Camion::query()->with('choferActual')->orderBy('patente')->get()
            ->map(fn (Camion $c): array => [
                $c->id,
                $c->patente,
                $c->marca,
                $c->modelo,
                $c->anio,
                (float) $c->capacidad_kg,
                (bool) $c->arrendado,
                $c->arriendo_monto,
                $c->arriendo_monto === null ? null : PeriodoDeArriendo::from($c->arriendo_periodo)->etiqueta(),
                $c->rendimiento_km_l !== null ? (float) $c->rendimiento_km_l : null,
                $c->estado_operativo,
                $c->choferActual?->nombre_cifrado,
            ]);

        return $this->tabla('Camiones', ['ID', 'Patente', 'Marca', 'Modelo', 'Año', 'Capacidad (kg)', 'Arrendado', 'Monto del arriendo (CLP)', 'Periodo del arriendo', 'Rendimiento (km/L)', 'Estado', 'Chofer asignado'], $filas);
    }

    private function puntos(): Tabla
    {
        $filas = Punto::query()->with(['sector', 'dispositivo'])->orderBy('id')->get()
            ->map(fn (Punto $p): array => [
                $p->id,
                $p->nombre,
                $p->sectorResuelto(),
                $p->tipo_punto,
                $p->direccion,
                (float) $p->latitud,
                (float) $p->longitud,
                (bool) $p->activo,
                $p->porcentaje_llenado,
                $p->estado_llenado ?? 'Sin medición',
                $p->origen_actualizacion,
                Fecha::hora($p->ultima_actualizacion_estado),
                $p->dispositivo?->codigo_hardware,
                (bool) $p->requiere_revision,
            ]);

        return $this->tabla('Puntos', ['ID', 'Nombre', 'Sector', 'Tipo', 'Dirección', 'Latitud', 'Longitud', 'Activo', 'Nivel (%)', 'Estado de llenado', 'Origen del dato', 'Última actualización', 'Sensor', 'Por revisar'], $filas);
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

    /**
     * @return list<Tabla>
     */
    private function rutasYParadas(CarbonImmutable $inicio, CarbonImmutable $fin): array
    {
        $rutas = $this->rutasDelPeriodo($inicio, $fin);

        $resumen = $rutas->map(fn (Ruta $r): array => [
            $r->id,
            Fecha::dia($r->fecha_programada),
            $r->estado,
            $r->chofer->nombre_cifrado,
            $r->camion->patente,
            $r->paradas->count(),
            $r->paradas->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO)->count(),
            (float) $r->distancia_estimada_km,
            (float) $r->distancia_real_km,
            $r->duracion_estimada_min,
            Fecha::hora($r->hora_inicio_real),
            Fecha::hora($r->hora_termino_real),
            $r->motivo_cancelacion,
        ]);

        $paradas = collect();
        foreach ($rutas as $r) {
            foreach ($r->paradas->sortBy('orden_parada') as $p) {
                $paradas->push([
                    $r->id,
                    Fecha::dia($r->fecha_programada),
                    $p->orden_parada,
                    $p->punto?->nombre,
                    $p->punto?->sectorResuelto(),
                    $p->estado_parada,
                    $p->estado_llenado_inicial,
                    $p->porcentaje_llenado_al_vaciar,
                    Fecha::hora($p->hora_estimada_llegada),
                    Fecha::hora($p->hora_real_recoleccion),
                    $p->observaciones,
                ]);
            }
        }

        return [
            $this->tabla('Rutas', ['Ruta', 'Fecha', 'Estado', 'Chofer', 'Camión', 'Paradas', 'Recolectadas', 'Km estimados', 'Km reales', 'Minutos estimados', 'Inicio real', 'Término real', 'Motivo de cancelación'], $resumen),
            $this->tabla('Paradas', ['Ruta', 'Fecha', 'Orden', 'Punto', 'Sector', 'Estado', 'Estado inicial', 'Nivel al vaciar (%)', 'Llegada estimada', 'Recolectado el', 'Observaciones'], $paradas),
        ];
    }

    private function recolecciones(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        $filas = RutaPunto::query()
            ->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO)
            ->whereBetween('hora_real_recoleccion', [$inicio->utc(), $fin->utc()])
            ->with(['punto.sector', 'ruta.chofer', 'ruta.camion'])
            ->orderBy('hora_real_recoleccion')
            ->get()
            ->map(fn (RutaPunto $p): array => [
                Fecha::hora($p->hora_real_recoleccion),
                $p->punto?->nombre,
                $p->punto?->sectorResuelto(),
                $p->porcentaje_llenado_al_vaciar,
                $p->ruta_id,
                $p->ruta?->chofer->nombre_cifrado,
                $p->ruta?->camion->patente,
                (bool) $p->sincronizado_offline,
                $p->observaciones,
            ]);

        return $this->tabla('Recolecciones', ['Fecha y hora', 'Punto', 'Sector', 'Nivel al vaciar (%)', 'Ruta', 'Chofer', 'Camión', 'Enviada sin conexión', 'Observaciones'], $filas);
    }

    private function lecturas(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        $filas = LecturaPunto::query()
            ->whereBetween('medido_en', [$inicio->utc(), $fin->utc()])
            ->with('punto.sector')
            ->orderBy('medido_en')->orderBy('id')
            ->get()
            ->map(fn (LecturaPunto $l): array => [
                Fecha::hora($l->medido_en),
                $l->punto?->nombre,
                $l->punto?->sectorResuelto(),
                $l->origen,
                $l->distancia_cm !== null ? (float) $l->distancia_cm : null,
                $l->porcentaje_llenado,
                $l->estado_llenado,
                $l->bateria_voltaje !== null ? (float) $l->bateria_voltaje : null,
                $l->rssi_dbm,
            ]);

        return $this->tabla('Lecturas', ['Fecha y hora', 'Punto', 'Sector', 'Origen', 'Distancia (cm)', 'Nivel (%)', 'Estado', 'Batería (V)', 'Señal (dBm)'], $filas);
    }

    private function combustible(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        $filas = CargaCombustible::query()
            ->whereBetween('cargada_en', [$inicio->utc(), $fin->utc()])
            ->with(['chofer', 'camion'])
            ->orderBy('cargada_en')
            ->get()
            ->map(fn (CargaCombustible $c): array => [
                Fecha::hora($c->cargada_en),
                $c->camion->patente,
                $c->chofer->nombre_cifrado,
                CargaCombustible::TIPOS[$c->tipo] ?? $c->tipo,
                $c->precio_litro,
                $c->litros,
                $c->monto,
                $c->ruta_id,
            ]);

        return $this->tabla('Combustible', ['Fecha y hora', 'Camión', 'Chofer', 'Tipo', 'Precio por litro (CLP)', 'Litros', 'Monto (CLP)', 'Ruta'], $filas);
    }

    private function desvios(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        $filas = DesvioRuta::query()
            ->whereBetween('inicio_en', [$inicio->utc(), $fin->utc()])
            ->orderBy('inicio_en')
            ->get();
        $choferes = Chofer::query()->whereIn('id', $filas->pluck('chofer_id'))->get()->keyBy('id');
        $camiones = Camion::query()->whereIn('id', $filas->pluck('camion_id'))->get()->keyBy('id');

        return $this->tabla('Desvíos', ['Inicio', 'Fin', 'Ruta', 'Chofer', 'Camión', 'Distancia (m)', 'Separación máxima (m)', 'Motivo', 'Detalle', 'Latitud', 'Longitud', 'Revisado el'], $filas->map(fn (DesvioRuta $d): array => [
            Fecha::hora($d->inicio_en),
            Fecha::hora($d->fin_en),
            $d->ruta_id,
            $choferes->get($d->chofer_id)?->nombre_cifrado,
            $camiones->get($d->camion_id)?->patente,
            $d->distancia_m,
            $d->max_separacion_m,
            $d->motivo_codigo,
            $d->motivo_texto,
            (float) $d->centro_latitud,
            (float) $d->centro_longitud,
            Fecha::hora($d->revisado_en),
        ]));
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
