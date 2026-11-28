<?php

namespace App\Support;

/**
 * Neutraliza la inyección de fórmulas en CSV y hojas de cálculo: un texto que
 * empieza con `=`, `+`, `-`, `@`, tabulación o retorno se antepone con `'` para
 * que se lea como texto. Los números con signo se dejan tal cual.
 */
final class CeldaSegura
{
    public static function texto(mixed $valor): string
    {
        $texto = (string) $valor;

        if (preg_match('/^[+-]?[\d.,]+(\s?%)?$/', $texto) === 1) {
            return $texto;
        }

        return preg_match('/^[\s]*[=+\-@]|^[\t\r]/', $texto) === 1 ? "'".$texto : $texto;
    }
}
