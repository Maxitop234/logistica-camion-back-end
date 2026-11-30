<?php

namespace App\Services\Rutas;

use App\Models\Chofer;
use App\Models\Punto;
use App\Services\GpsTelemetryService;
use Illuminate\Support\Collection;

/**
 * Qué puntos lleva cada ruta: la lista elegida a mano o el criterio pedido
 * («llenos» o «cercanos» al punto de referencia del chofer). El panel aplica
 * las mismas reglas para la vista previa.
 *
 * @phpstan-type Pedido array{
 *     manual: bool,
 *     punto_ids: list<int>|null,
 *     cantidad: int|null,
 *     criterio: string,
 *     referencia: array{0: float, 1: float}|null
 * }
 */
class SeleccionDePuntos
{
    public const LLENOS = 'llenos';

    public const CERCANOS = 'cercanos';

    public const SIN_REFERENCIA = 'Este chofer no tiene ubicación; elige el origen en el mapa.';

    private const CAMBIARON_LOS_LLENOS = 'Cambiaron los puntos más llenos de esa fecha mientras se preparaba la ruta. Revisa la propuesta actualizada y vuelve a confirmar.';

    private const CAMBIARON_LOS_CERCANOS = 'Cambiaron los puntos más cercanos o la ubicación del chofer mientras se preparaba la ruta. Revisa la propuesta actualizada y vuelve a confirmar.';

    public function __construct(private readonly GpsTelemetryService $gps) {}

    /**
     * La referencia de cercanía es el origen elegido en el mapa o, si no, la
     * posición GPS reciente del chofer o la última que se le conozca.
     *
     * @param  array<string, mixed>  $datos  Campos validados de una ruta.
     * @return Pedido
     *
     * @throws RutaNoDisponible
     */
    public function pedido(Chofer $chofer, array $datos): array
    {
        $manual = filter_var($datos['manual'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $criterio = (string) ($datos['criterio'] ?? self::LLENOS);
        $referencia = null;

        if (! $manual && $criterio === self::CERCANOS) {
            $origen = $datos['origen'] ?? [];
            if (isset($origen['latitud'], $origen['longitud']) && ($origen['tipo'] ?? Extremo::MANUAL) === Extremo::MANUAL) {
                $referencia = [(float) $origen['latitud'], (float) $origen['longitud']];
            } else {
                $posicion = $this->gps->posicionReciente($chofer) ?? $this->gps->ultimaPosicion($chofer);
                if ($posicion === null) {
                    throw new RutaNoDisponible(self::SIN_REFERENCIA);
                }
                $referencia = [$posicion->latitud, $posicion->longitud];
            }
        }

        return [
            'manual' => $manual,
            'punto_ids' => isset($datos['punto_ids']) ? array_map(intval(...), array_values($datos['punto_ids'])) : null,
            'cantidad' => isset($datos['cantidad']) ? (int) $datos['cantidad'] : null,
            'criterio' => $criterio,
            'referencia' => $referencia,
        ];
    }

    /**
     * Las listas a mano (o sin cantidad) se usan tal cual. Después los pedidos
     * por cercanía toman por turnos su punto libre más cercano y, de lo que
     * queda, los pedidos por llenado reciben los más llenos. Si un pedido
     * automático trae la lista que vio el usuario, debe seguir siendo la misma.
     *
     * @param  Collection<int, Punto>  $disponibles
     * @param  list<Pedido>  $pedidos
     * @return list<Collection<int, Punto>> En el orden de los pedidos.
     *
     * @throws RutaNoDisponible
     */
    public function resolver(Collection $disponibles, array $pedidos): array
    {
        $libres = $disponibles->keyBy('id');
        $elegidos = array_fill(0, count($pedidos), null);

        $vistos = collect($pedidos)->flatMap(fn (array $p): array => $p['punto_ids'] ?? []);
        if ($vistos->count() !== $vistos->unique()->count()) {
            throw new RutaNoDisponible('Un mismo punto no puede ir en dos rutas.');
        }
        $perdidos = $vistos->reject(fn (int $id): bool => $libres->has($id));
        if ($perdidos->isNotEmpty()) {
            $nombres = Punto::whereIn('id', $perdidos)->orderBy('id')->limit(5)->pluck('nombre')->implode(', ');
            throw new RutaNoDisponible("Algún punto ya no está disponible para esa fecha: {$nombres}. Revisa el reparto actualizado.", 409);
        }

        foreach ($pedidos as $i => $pedido) {
            if ($pedido['punto_ids'] !== null && ($pedido['manual'] || $pedido['cantidad'] === null)) {
                $elegidos[$i] = $libres->only($pedido['punto_ids'])->values();
                $libres->forget($pedido['punto_ids']);
            }
        }

        $cupos = [];
        foreach ($pedidos as $i => $pedido) {
            if ($elegidos[$i] === null) {
                $cupos[$i] = $pedido['cantidad'] ?? $libres->count();
            }
        }
        if (array_sum($cupos) > $libres->count()) {
            $quedan = $libres->count() === 1 ? 'Solo queda 1 punto disponible' : "Solo quedan {$libres->count()} puntos disponibles";

            throw new RutaNoDisponible("{$quedan} para esa fecha. Revisa la cantidad.", 409);
        }

        $cercanos = array_filter($cupos, fn (int $i): bool => $pedidos[$i]['criterio'] === self::CERCANOS, ARRAY_FILTER_USE_KEY);
        foreach ($this->porTurnosDeCercania($libres, $cercanos, $pedidos) as $i => $puntos) {
            $vista = $pedidos[$i]['punto_ids'];
            if ($vista !== null && $puntos->pluck('id')->diff($vista)->isNotEmpty()) {
                throw new RutaNoDisponible(self::CAMBIARON_LOS_CERCANOS, 409);
            }
            $elegidos[$i] = $puntos;
        }

        $llenos = array_diff_key($cupos, $cercanos);
        $mejores = CreadorDeRutas::masLlenos($libres->values(), (int) array_sum($llenos))->keyBy('id');
        foreach ($llenos as $i => $cupo) {
            $vista = $pedidos[$i]['punto_ids'];
            if ($vista === null) {
                continue;
            }
            if (! $mejores->has($vista)) {
                throw new RutaNoDisponible(self::CAMBIARON_LOS_LLENOS, 409);
            }
            $elegidos[$i] = $mejores->only($vista)->values();
            $mejores->forget($vista);
        }
        foreach ($llenos as $i => $cupo) {
            if ($elegidos[$i] === null) {
                $elegidos[$i] = $mejores->take($cupo)->values();
                $mejores->forget($elegidos[$i]->pluck('id')->all());
            }
        }

        /** @var list<Collection<int, Punto>> $elegidos */
        return $elegidos;
    }

    /**
     * En el orden de los pedidos, cada uno toma su punto libre más cercano en
     * línea recta (en empate, el más lleno) hasta completar su cupo.
     *
     * @param  Collection<int, Punto>  $libres  Se vacía de lo que se toma.
     * @param  array<int, int>  $cupos
     * @param  list<Pedido>  $pedidos
     * @return array<int, Collection<int, Punto>>
     */
    private function porTurnosDeCercania(Collection $libres, array $cupos, array $pedidos): array
    {
        $porLlenado = CreadorDeRutas::masLlenos($libres->values(), $libres->count())->keyBy('id');
        $tomados = array_map(static fn (): array => [], $cupos);
        $faltan = array_sum($cupos);

        while ($faltan > 0) {
            foreach ($cupos as $i => $cupo) {
                if (count($tomados[$i]) >= $cupo) {
                    continue;
                }
                [$latitud, $longitud] = $pedidos[$i]['referencia'] ?? [0.0, 0.0];
                $mejor = null;
                $menor = INF;
                foreach ($porLlenado as $punto) {
                    $metros = $this->gps->haversineMetros($latitud, $longitud, (float) $punto->latitud, (float) $punto->longitud);
                    if ($metros < $menor) {
                        $menor = $metros;
                        $mejor = $punto;
                    }
                }
                if ($mejor === null) {
                    break 2;
                }
                $tomados[$i][] = $mejor;
                $porLlenado->forget($mejor->id);
                $libres->forget($mejor->id);
                $faltan--;
            }
        }

        return array_map(static fn (array $puntos): Collection => collect($puntos), $tomados);
    }
}
