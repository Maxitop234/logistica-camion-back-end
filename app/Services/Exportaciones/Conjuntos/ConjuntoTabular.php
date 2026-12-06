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

    public function tabla(CarbonImmutable $inicio, CarbonImmutable $fin): Tabla
    {
        return new Tabla($this->nombre(), $this->columnas(), $this->filas($this->consulta($inicio, $fin)->getModels()));
    }
}
