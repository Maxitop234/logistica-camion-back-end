<?php

namespace App\Services\Exportaciones\Conjuntos;

use App\Services\Exportaciones\Tabla;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Conjunto que es un listado de registros: la consulta filtra y ordena en la
 * base de datos y cada registro se convierte en una fila. La exportación lee
 * la consulta completa y los reportes del panel la paginan, con las mismas
 * columnas y el mismo orden.
 *
 * @template TModel of Model
 */
abstract class ConjuntoTabular
{
    /**
     * Nombre de la tabla (hoja de Excel o archivo CSV).
     */
    abstract public function nombre(): string;

    /**
     * @return list<string>
     */
    abstract public function columnas(): array;

    /**
     * Registros del período, con sus relaciones y un orden estable (la última
     * columna de orden es única, para que las páginas no se mezclen).
     *
     * @param  CarbonImmutable  $inicio  Inicio del primer día (zona de la operación).
     * @param  CarbonImmutable  $fin  Fin del último día (zona de la operación).
     * @return Builder<TModel>
     */
    abstract public function consulta(CarbonImmutable $inicio, CarbonImmutable $fin): Builder;

    /**
     * @param  TModel  $registro
     * @return list<mixed>
     */
    abstract protected function fila(Model $registro): array;

    /**
     * Los catálogos (choferes, camiones y puntos) son la foto actual y no
     * dependen del período.
     */
    public function usaPeriodo(): bool
    {
        return true;
    }

    /**
     * @return list<Filtro>
     */
    public function filtros(): array
    {
        return [];
    }

    /**
     * Columnas que se pueden ordenar en la base de datos: etiqueta de la
     * columna => columna SQL. Las que se descifran o se calculan no se ordenan.
     *
     * @return array<string, literal-string>
     */
    public function ordenables(): array
    {
        return [];
    }

    /**
     * Aplica un filtro ya validado y normalizado.
     *
     * @param  Builder<TModel>  $consulta
     */
    protected function filtrar(Builder $consulta, string $clave, string|bool $valor): void {}

    /**
     * Consulta del período con los filtros y el orden pedidos. Los filtros
     * vacíos o desconocidos se ignoran; sin orden se usa el de la tabla.
     *
     * @param  array<string, mixed>  $valores  Clave del filtro => valor validado.
     * @return Builder<TModel>
     */
    public function consultaFiltrada(CarbonImmutable $inicio, CarbonImmutable $fin, array $valores = [], ?string $orden = null, string $direccion = 'asc'): Builder
    {
        $consulta = $this->consulta($inicio, $fin);

        foreach ($this->filtros() as $filtro) {
            $valor = $valores[$filtro->clave] ?? null;
            if ($valor === null || $valor === '') {
                continue;
            }
            $this->filtrar($consulta, $filtro->clave, $filtro->normalizar($valor));
        }

        $columna = $orden === null ? null : ($this->ordenables()[$orden] ?? null);
        if ($columna !== null) {
            // La columna sale de ordenables(), nunca del texto del usuario. Las
            // celdas vacías quedan al final en ambos sentidos.
            $consulta->reorder()
                ->orderByRaw($columna.($direccion === 'desc' ? ' desc' : ' asc').' nulls last')
                ->orderBy($consulta->getModel()->getQualifiedKeyName());
        }

        return $consulta;
    }

    /**
     * @param  iterable<TModel>  $registros  Todos los registros o los de una página.
     * @return list<list<mixed>>
     */
    public function filas(iterable $registros): array
    {
        $filas = [];
        foreach ($registros as $registro) {
            $filas[] = $this->fila($registro);
        }

        return $filas;
    }

    /**
     * Una página de la tabla filtrada, con el total de filas.
     *
     * @param  array<string, mixed>  $valores  Clave del filtro => valor validado.
     * @return array{filas: list<list<mixed>>, total: int}
     */
    public function pagina(CarbonImmutable $inicio, CarbonImmutable $fin, array $valores, ?string $orden, string $direccion, int $pagina, int $porPagina): array
    {
        $consulta = $this->consultaFiltrada($inicio, $fin, $valores, $orden, $direccion);
        $total = $consulta->toBase()->getCountForPagination();

        return [
            'filas' => $this->filas($consulta->forPage($pagina, $porPagina)->getModels()),
            'total' => $total,
        ];
    }

    public function tabla(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        return $this->tablaFiltrada($inicio, $fin);
    }

    /**
     * La tabla completa con los filtros y el orden de la vista del panel.
     *
     * @param  array<string, mixed>  $valores  Clave del filtro => valor validado.
     */
    public function tablaFiltrada(CarbonImmutable $inicio, CarbonImmutable $fin, array $valores = [], ?string $orden = null, string $direccion = 'asc'): Tabla
    {
        return new Tabla(
            $this->nombre(),
            $this->columnas(),
            $this->filas($this->consultaFiltrada($inicio, $fin, $valores, $orden, $direccion)->getModels()),
        );
    }

    /**
     * Filtros aplicados en palabras, para el encabezado del archivo: las
     * selecciones con su etiqueta y los booleanos como Sí o No.
     *
     * @param  array<string, mixed>  $valores  Clave del filtro => valor validado.
     * @return list<array{0: string, 1: string}>
     */
    public function describirFiltros(array $valores): array
    {
        $descripcion = [];
        foreach ($this->filtros() as $filtro) {
            $valor = $valores[$filtro->clave] ?? null;
            if ($valor === null || $valor === '') {
                continue;
            }
            $descripcion[] = [$filtro->etiqueta, $filtro->describir($filtro->normalizar($valor))];
        }

        return $descripcion;
    }
}
