<?php

namespace App\Services\Rutas;

use RuntimeException;

/**
 * La ruta no se puede crear; el mensaje es apto para el usuario.
 */
class RutaNoDisponible extends RuntimeException
{
    public function __construct(string $mensaje, public readonly int $estado = 422)
    {
        parent::__construct($mensaje);
    }
}
