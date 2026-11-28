<?php

use App\Services\Rutas\MejoraLocalDeOrden;

/**
 * Matriz de distancias en línea recta entre posiciones sobre un eje.
 *
 * @param  list<float>  $posiciones
 * @return array<int, array<int, float>>
 */
function matrizEnLinea(array $posiciones): array
{
    return array_map(fn (float $a): array => array_map(fn (float $b): float => abs($a - $b), $posiciones), $posiciones);
}

test('acorta un orden con idas y vueltas dejando fijos el inicio y el fin', function () {
    // Inicio en 0, paradas en 100, 200, 300 y 400, fin en 500.
    $matriz = matrizEnLinea([0, 100, 200, 300, 400, 500]);

    $mejorado = MejoraLocalDeOrden::mejorar([3, 1, 4, 2], $matriz, 0, 5);

    expect($mejorado)->toBe([1, 2, 3, 4])
        ->and(MejoraLocalDeOrden::costo($mejorado, $matriz, 0, 5))->toBe(500.0);
});

test('no cambia un orden que ya es el más corto', function () {
    $matriz = matrizEnLinea([0, 100, 200, 300]);

    expect(MejoraLocalDeOrden::mejorar([1, 2], $matriz, 0, 3))->toBe([1, 2]);
});

test('respeta el sentido de las calles en matrices asimétricas', function () {
    // Ir de 1 a 2 es corto; volver de 2 a 1 es muy largo.
    $matriz = [
        [0, 10, 50, 100],
        [100, 0, 10, 50],
        [100, 900, 0, 10],
        [100, 100, 100, 0],
    ];

    expect(MejoraLocalDeOrden::mejorar([2, 1], $matriz, 0, 3))->toBe([1, 2]);
});
