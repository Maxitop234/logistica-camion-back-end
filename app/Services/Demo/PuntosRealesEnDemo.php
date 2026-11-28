<?php

namespace App\Services\Demo;

use App\Models\Dispositivo;
use App\Models\Punto;
use App\Models\User;
use App\Services\Iot\VinculacionDeDispositivos;
use Database\Seeders\DemoSeeder;

/**
 * Solo en la demostración: cuando ya hay puntos importados, reemplazan a los
 * puntos de ejemplo (que se desactivan, conservando su historial) y reciben
 * niveles aleatorios de ejemplo. En el ambiente real no hace nada.
 */
class PuntosRealesEnDemo
{
    /** Rangos de porcentaje: vacío, bajo, medio, alto y lleno. */
    private const RANGOS = [[0, 10], [11, 40], [41, 70], [71, 89], [90, 100]];

    public function __construct(private readonly VinculacionDeDispositivos $vinculacion) {}

    public function aplicar(): void
    {
        if (! config('app.demo_mode')) {
            return;
        }

        $importados = Punto::query()->whereNotNull('codigo_externo')->where('activo', true)->orderBy('id')->get();
        if ($importados->isEmpty()) {
            return;
        }

        // Mezcla de los cinco niveles repartida al azar entre los que no tienen medición.
        $sinNivel = $importados->whereNull('porcentaje_llenado')->shuffle()->values();
        foreach ($sinNivel as $i => $punto) {
            [$min, $max] = self::RANGOS[$i % count(self::RANGOS)];
            $porcentaje = random_int($min, $max);
            $punto->update([
                'porcentaje_llenado' => $porcentaje,
                'estado_llenado' => Punto::clasificarEstado($porcentaje),
                'ultima_actualizacion_estado' => now(),
                'origen_actualizacion' => Punto::ORIGEN_MANUAL,
            ]);
        }

        $ejemplo = Punto::query()
            ->whereNull('codigo_externo')
            ->whereIn('nombre', DemoSeeder::NOMBRES_DE_PUNTOS)
            ->where('activo', true)
            ->whereDoesntHave('paradaActiva')
            ->get();
        $admin = User::query()->where('role', 'administrador')->orderBy('id')->first();
        $libres = Punto::query()->whereNotNull('codigo_externo')->where('activo', true)
            ->whereDoesntHave('dispositivo')->inRandomOrder()->get();

        foreach (Dispositivo::query()->whereIn('punto_id', $ejemplo->pluck('id'))->where('es_simulado', true)->get() as $sensor) {
            $destino = $libres->shift();
            if ($destino === null || $admin === null) {
                break;
            }
            $this->vinculacion->mover($sensor, $destino, $admin);
        }

        Punto::query()->whereIn('id', $ejemplo->pluck('id'))->update(['activo' => false]);
    }
}
