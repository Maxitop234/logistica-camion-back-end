<?php

namespace App\Services\Reportes;

use App\Services\Exportaciones\CatalogoDeConjuntos;
use App\Services\Exportaciones\Conjuntos\ConjuntoTabular;
use App\Services\Exportaciones\Conjuntos\Filtro;
use App\Services\Exportaciones\Fecha;
use App\Support\DiaDeNegocio;
use Carbon\CarbonImmutable;

/**
 * Sección Reportes del panel: muestra las tablas de la exportación página
 * por página, con filtros y orden aplicados en la base de datos. Las filas son
 * las mismas que las del Excel, sin RUT ni teléfonos.
 */
class ConsultorDeReportes
{
    public const POR_PAGINA = 50;

    public const MAX_POR_PAGINA = 200;

    public function __construct(private readonly CatalogoDeConjuntos $catalogo) {}

    /**
     * Tablas disponibles con sus columnas, filtros (y opciones) y columnas
     * que se pueden ordenar.
     *
     * @return list<array{clave: string, nombre: string, conjunto: string, usa_periodo: bool, columnas: list<string>, ordenables: list<string>, filtros: list<array{clave: string, etiqueta: string, tipo: string, opciones: list<array{valor: int|string, etiqueta: string}>}>}>
     */
    public function catalogo(): array
    {
        $tablas = [];
        foreach (array_keys(CatalogoDeConjuntos::TABLAS) as $clave) {
            $tabla = $this->catalogo->tablaDeReporte($clave);
            $tablas[] = [
                'clave' => $clave,
                'nombre' => $tabla->nombre(),
                'conjunto' => $this->catalogo->conjuntoDeTabla($clave),
                'usa_periodo' => $tabla->usaPeriodo(),
                'columnas' => $tabla->columnas(),
                'ordenables' => array_keys($tabla->ordenables()),
                'filtros' => array_map(static fn (Filtro $f): array => [
                    'clave' => $f->clave,
                    'etiqueta' => $f->etiqueta,
                    'tipo' => $f->tipo,
                    'opciones' => $f->opciones(),
                ], $tabla->filtros()),
            ];
        }

        return $tablas;
    }

    /**
     * @param  key-of<CatalogoDeConjuntos::TABLAS>  $clave
     * @param  string|null  $desde  Primer día (`Y-m-d`); se ignora si la tabla no usa período.
     * @param  string|null  $hasta  Último día (`Y-m-d`).
     * @param  array<string, mixed>  $filtros  Valores ya validados.
     * @return array{data: array{clave: string, nombre: string, columnas: list<string>, filas: list<list<mixed>>}, meta: array{pagina: int, por_pagina: int, total: int, ultima_pagina: int}}
     */
    public function pagina(string $clave, ?string $desde, ?string $hasta, array $filtros = [], ?string $orden = null, string $direccion = 'asc', int $pagina = 1, int $porPagina = self::POR_PAGINA): array
    {
        $tabla = $this->catalogo->tablaDeReporte($clave);
        [$inicio, $fin] = $this->periodo($tabla, $desde, $hasta);

        $porPagina = min(max($porPagina, 1), self::MAX_POR_PAGINA);
        $pagina = max($pagina, 1);
        $resultado = $tabla->pagina($inicio, $fin, $filtros, $orden, $direccion, $pagina, $porPagina);

        return [
            'data' => [
                'clave' => $clave,
                'nombre' => $tabla->nombre(),
                'columnas' => $tabla->columnas(),
                'filas' => array_map(
                    static fn (array $fila): array => array_map(self::celda(...), $fila),
                    $resultado['filas'],
                ),
            ],
            'meta' => [
                'pagina' => $pagina,
                'por_pagina' => $porPagina,
                'total' => $resultado['total'],
                'ultima_pagina' => max(1, (int) ceil($resultado['total'] / $porPagina)),
            ],
        ];
    }

    /**
     * @param  ConjuntoTabular<*>  $tabla
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function periodo(ConjuntoTabular $tabla, ?string $desde, ?string $hasta): array
    {
        if (! $tabla->usaPeriodo() || $desde === null || $hasta === null) {
            return [DiaDeNegocio::hoy(), DiaDeNegocio::hoy()->endOfDay()];
        }

        return [DiaDeNegocio::inicioDelDia($desde), DiaDeNegocio::finDelDia($hasta)];
    }

    /**
     * Celda para JSON: las fechas en ISO 8601 (día `Y-m-d`, instante en UTC).
     */
    private static function celda(mixed $valor): mixed
    {
        if (! $valor instanceof Fecha) {
            return $valor;
        }

        return $valor->conHora
            ? $valor->valor->utc()->format('Y-m-d\TH:i:s\Z')
            : $valor->valor->format('Y-m-d');
    }
}
