<?php

namespace App\Services\Rutas;

/**
 * Mejora local de un orden de visita (2-opt y Or-opt) sobre una matriz de
 * distancias, con inicio y fin fijos. La matriz puede ser asimétrica (calles de
 * un solo sentido), así que cada cambio se evalúa con el recorrido completo.
 */
final class MejoraLocalDeOrden
{
    private const TIEMPO_MAXIMO_S = 1.5;

    /**
     * @param  list<int>  $orden  Índices de las paradas en la matriz.
     * @param  array<int, array<int, float|null>>  $matriz  Metros; `null` = sin camino.
     * @return list<int> El orden mejorado, o el mismo si no hay uno más corto.
     */
    public static function mejorar(array $orden, array $matriz, int $inicio, int $fin): array
    {
        $mejor = $orden;
        $costo = self::costo($mejor, $matriz, $inicio, $fin);
        $n = count($orden);
        $limite = microtime(true) + self::TIEMPO_MAXIMO_S;

        do {
            $cambio = false;
            for ($i = 0; $i < $n && microtime(true) < $limite; $i++) {
                for ($j = 0; $j < $n; $j++) {
                    foreach (self::vecinos($mejor, $i, $j) as $candidato) {
                        $nuevo = self::costo($candidato, $matriz, $inicio, $fin);
                        if ($nuevo < $costo - 1.0) {
                            $mejor = $candidato;
                            $costo = $nuevo;
                            $cambio = true;
                        }
                    }
                }
            }
        } while ($cambio && microtime(true) < $limite);

        return $mejor;
    }

    /**
     * 2-opt (invertir el tramo i..j) y Or-opt (mover 1 a 3 paradas desde i a j).
     *
     * @param  list<int>  $orden
     * @return iterable<list<int>>
     */
    private static function vecinos(array $orden, int $i, int $j): iterable
    {
        if ($j > $i) {
            yield [...array_slice($orden, 0, $i), ...array_reverse(array_slice($orden, $i, $j - $i + 1)), ...array_slice($orden, $j + 1)];
        }
        foreach ([1, 2, 3] as $largo) {
            if ($i + $largo > count($orden) || $j === $i) {
                continue;
            }
            $resto = $orden;
            $tramo = array_splice($resto, $i, $largo);
            if ($j <= count($resto)) {
                array_splice($resto, $j, 0, $tramo);
                yield $resto;
            }
        }
    }

    /**
     * @param  list<int>  $orden
     * @param  array<int, array<int, float|null>>  $matriz
     */
    public static function costo(array $orden, array $matriz, int $inicio, int $fin): float
    {
        $total = 0.0;
        $actual = $inicio;
        foreach ([...$orden, $fin] as $siguiente) {
            $total += $matriz[$actual][$siguiente] ?? 1e9;
            $actual = $siguiente;
        }

        return $total;
    }
}
