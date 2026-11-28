<?php

namespace App\Http\Requests\Ruta;

final class ReglasDeExtremos
{
    /**
     * Origen (GPS del chofer o punto del mapa) y destino (planta o punto del
     * mapa) bajo el prefijo indicado, p. ej. `rutas.*.`.
     *
     * @return array<string, array<int, string>>
     */
    public static function reglas(string $prefijo = ''): array
    {
        $reglas = [];
        foreach (['origen' => 'gps,manual', 'destino' => 'planta,manual'] as $extremo => $tipos) {
            $campo = $prefijo.$extremo;
            $reglas[$campo] = ['sometimes', 'array'];
            $reglas["{$campo}.tipo"] = ['sometimes', "in:{$tipos}"];
            foreach (['latitud' => ['longitud', '-90,90'], 'longitud' => ['latitud', '-180,180']] as $eje => [$otro, $rango]) {
                $reglas["{$campo}.{$eje}"] = [
                    "required_if:{$campo}.tipo,manual",
                    "required_with:{$campo}.{$otro}",
                    'numeric',
                    "between:{$rango}",
                ];
            }
        }

        return $reglas;
    }
}
