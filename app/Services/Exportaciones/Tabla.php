<?php

namespace App\Services\Exportaciones;

/**
 * Una tabla exportable. Las celdas conservan su tipo (texto, número, booleano
 * o fecha) y cada formato las escribe a su manera.
 */
final readonly class Tabla
{
    /**
     * @param  list<string>  $columnas
     * @param  list<list<mixed>>  $filas
     */
    public function __construct(
        public string $nombre,
        public array $columnas,
        public array $filas,
    ) {}
}
