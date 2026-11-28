<?php

namespace App\Services\Rutas;

use App\Models\Punto;
use Illuminate\Support\Collection;

/**
 * Reparte puntos entre varios choferes: primero los llenos, cada chofer con una
 * zona compacta (agrupamiento por cercanía con cupo) y los excedentes sin ruta.
 */
class RepartidorDePuntos
{
    private const ITERACIONES = 12;

    /**
     * @param  Collection<int, Punto>  $puntos
     * @return array{grupos: list<list<Punto>>, sin_asignar: list<Punto>}
     */
    public function repartir(Collection $puntos, int $choferes, int $maximo): array
    {
        $porPrioridad = $puntos->sortBy([
            fn (Punto $a, Punto $b): int => [$b->estado_llenado === Punto::ESTADO_LLENO, $b->porcentaje_llenado, $a->id]
                <=> [$a->estado_llenado === Punto::ESTADO_LLENO, $a->porcentaje_llenado, $b->id],
        ])->values()->all();

        $elegidos = array_slice($porPrioridad, 0, $choferes * $maximo);
        $sinAsignar = array_slice($porPrioridad, $choferes * $maximo);
        $grupos = array_fill(0, $choferes, []);
        if ($elegidos === []) {
            return ['grupos' => $grupos, 'sin_asignar' => $sinAsignar];
        }

        $zonas = min($choferes, count($elegidos));
        // Cargas parecidas (hasta 25 % sobre el promedio) sin romper las zonas,
        // y nunca sobre el máximo pedido.
        $cupo = min($maximo, (int) ceil(count($elegidos) / $zonas * 1.25));
        $centros = $this->semillas($elegidos, $zonas);

        for ($i = 0; $i < self::ITERACIONES; $i++) {
            $asignacion = $this->asignar($elegidos, $centros, $cupo);
            $nuevos = [];
            foreach ($asignacion as $zona => $grupo) {
                $nuevos[$zona] = $grupo === [] ? $centros[$zona] : [
                    array_sum(array_map(static fn (Punto $p): float => (float) $p->latitud, $grupo)) / count($grupo),
                    array_sum(array_map(static fn (Punto $p): float => (float) $p->longitud, $grupo)) / count($grupo),
                ];
            }
            if ($nuevos === $centros) {
                break;
            }
            $centros = array_values($nuevos);
        }

        foreach ($this->asignar($elegidos, $centros, $cupo) as $zona => $grupo) {
            $grupos[$zona] = $grupo;
        }

        return ['grupos' => $grupos, 'sin_asignar' => $sinAsignar];
    }

    /**
     * Centros iniciales lo más separados posible (parte del punto prioritario).
     *
     * @param  list<Punto>  $puntos
     * @return list<array{0: float, 1: float}>
     */
    private function semillas(array $puntos, int $cantidad): array
    {
        $centros = [[(float) $puntos[0]->latitud, (float) $puntos[0]->longitud]];
        while (count($centros) < $cantidad) {
            $mejor = null;
            $mayor = -1.0;
            foreach ($puntos as $punto) {
                $cercania = min(array_map(fn (array $c): float => $this->distancia($punto, $c), $centros));
                if ($cercania > $mayor) {
                    $mayor = $cercania;
                    $mejor = $punto;
                }
            }
            $centros[] = [(float) $mejor?->latitud, (float) $mejor?->longitud];
        }

        return $centros;
    }

    /**
     * Cada punto va a la zona más cercana con cupo; primero los que más
     * perderían si no entraran en la suya.
     *
     * @param  list<Punto>  $puntos
     * @param  list<array{0: float, 1: float}>  $centros
     * @return list<list<Punto>>
     */
    private function asignar(array $puntos, array $centros, int $cupo): array
    {
        $preferencias = array_map(function (Punto $punto) use ($centros): array {
            $distancias = array_map(fn (array $c): float => $this->distancia($punto, $c), $centros);
            asort($distancias);
            $valores = array_values($distancias);

            return ['punto' => $punto, 'zonas' => array_keys($distancias), 'urgencia' => ($valores[1] ?? $valores[0]) - $valores[0]];
        }, $puntos);
        usort($preferencias, static fn (array $a, array $b): int => [$b['urgencia'], $a['punto']->id] <=> [$a['urgencia'], $b['punto']->id]);

        $grupos = array_fill(0, count($centros), []);
        foreach ($preferencias as $preferencia) {
            foreach ($preferencia['zonas'] as $zona) {
                if (count($grupos[$zona]) < $cupo) {
                    $grupos[$zona][] = $preferencia['punto'];

                    break;
                }
            }
        }

        return $grupos;
    }

    /**
     * @param  array{0: float, 1: float}  $centro
     */
    private function distancia(Punto $punto, array $centro): float
    {
        $dy = (float) $punto->latitud - $centro[0];
        $dx = ((float) $punto->longitud - $centro[1]) * cos(deg2rad($centro[0]));

        return sqrt($dx * $dx + $dy * $dy);
    }
}
