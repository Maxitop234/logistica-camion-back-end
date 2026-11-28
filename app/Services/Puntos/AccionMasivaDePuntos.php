<?php

namespace App\Services\Puntos;

use App\Models\AuditLog;
use App\Models\LecturaInvalida;
use App\Models\LecturaPunto;
use App\Models\Punto;
use App\Models\RutaPunto;
use App\Models\SolicitudPunto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Aplica una acción a varios puntos a la vez, revisando cada uno dentro de una
 * sola transacción. Los puntos en una ruta planificada o en curso se omiten, y
 * solo se borran de verdad los puntos sin historial.
 */
class AccionMasivaDePuntos
{
    public const DESACTIVAR = 'desactivar';

    public const REACTIVAR = 'reactivar';

    public const ELIMINAR = 'eliminar';

    public const CAMBIAR_SECTOR = 'cambiar_sector';

    public const CAMBIAR_TIPO = 'cambiar_tipo';

    /** @var list<string> */
    public const ACCIONES = [self::DESACTIVAR, self::REACTIVAR, self::ELIMINAR, self::CAMBIAR_SECTOR, self::CAMBIAR_TIPO];

    public const OMITIDO_EN_RUTA = 'en_ruta';

    public const OMITIDO_CON_HISTORIAL = 'con_historial';

    public const OMITIDO_SIN_CAMBIOS = 'sin_cambios';

    /**
     * Con `$simular` informa lo que pasaría sin modificar nada.
     *
     * @param  array<int, int>  $puntoIds
     * @return array{aplicados: list<int>, desactivados: list<int>, omitidos: list<array{id: int, nombre: string, activo: bool, codigo: string, motivo: string}>}
     */
    public function ejecutar(
        Request $request,
        string $accion,
        array $puntoIds,
        ?int $sectorId = null,
        ?string $tipoPunto = null,
        bool $desactivarConHistorial = false,
        bool $simular = false,
    ): array {
        return DB::transaction(function () use ($request, $accion, $puntoIds, $sectorId, $tipoPunto, $desactivarConHistorial, $simular): array {
            // Bloqueados y en orden de id: una ruta nueva no se cuela entre medio.
            $puntos = Punto::query()->whereKey($puntoIds)->orderBy('id')->lockForUpdate()->get();
            $historial = $accion === self::ELIMINAR ? $this->historialDe($puntos->modelKeys()) : [];

            $aplicados = [];
            $desactivados = [];
            $omitidos = [];

            foreach ($puntos as $punto) {
                $omitir = function (string $codigo, string $motivo) use ($punto, &$omitidos): void {
                    $omitidos[] = [
                        'id' => $punto->id,
                        'nombre' => $punto->nombre,
                        'activo' => (bool) $punto->activo,
                        'codigo' => $codigo,
                        'motivo' => $motivo,
                    ];
                };

                $parada = $punto->paradaActiva()->with('ruta.chofer')->first();
                if ($parada instanceof RutaPunto) {
                    $omitir(self::OMITIDO_EN_RUTA, "En la ruta #{$parada->ruta_id} de ({$parada->ruta->chofer->nombre_cifrado})");

                    continue;
                }

                if ($accion === self::ELIMINAR) {
                    $motivos = $historial[$punto->id] ?? [];
                    if ($punto->tieneSensorVinculado() || $punto->dispositivo()->exists()) {
                        $motivos[] = 'tiene un sensor vinculado';
                    }

                    if ($motivos !== []) {
                        $omitir(self::OMITIDO_CON_HISTORIAL, 'Tiene historial: '.implode(', ', $motivos));
                        if ($desactivarConHistorial && $punto->activo) {
                            $desactivados[] = $punto->id;
                            if (! $simular) {
                                $this->cambiarActivo($punto, false, $request);
                            }
                        }

                        continue;
                    }

                    $aplicados[] = $punto->id;
                    if (! $simular) {
                        $datos = ['punto_id' => $punto->id, 'nombre' => $punto->nombre, 'masivo' => true];
                        $punto->delete();
                        AuditLog::registrar('punto_eliminado', $request->user(), $request, $datos);
                    }

                    continue;
                }

                $sinCambios = match ($accion) {
                    self::DESACTIVAR => $punto->activo ? null : 'Ya estaba desactivado',
                    self::REACTIVAR => $punto->activo ? 'Ya estaba activo' : null,
                    self::CAMBIAR_SECTOR => $punto->sector_id === $sectorId ? 'Ya estaba en ese sector' : null,
                    default => $punto->tipo_punto === $tipoPunto ? 'Ya era de ese tipo' : null,
                };
                if ($sinCambios !== null) {
                    $omitir(self::OMITIDO_SIN_CAMBIOS, $sinCambios);

                    continue;
                }

                $aplicados[] = $punto->id;
                if ($simular) {
                    continue;
                }

                if ($accion === self::DESACTIVAR || $accion === self::REACTIVAR) {
                    $this->cambiarActivo($punto, $accion === self::REACTIVAR, $request);

                    continue;
                }

                $campo = $accion === self::CAMBIAR_SECTOR ? 'sector_id' : 'tipo_punto';
                $anterior = $punto->getAttribute($campo);
                $punto->update([$campo => $accion === self::CAMBIAR_SECTOR ? $sectorId : $tipoPunto]);
                AuditLog::registrar('punto_actualizado', $request->user(), $request, [
                    'punto_id' => $punto->id,
                    'campos' => [$campo],
                    'anterior' => $anterior,
                    'nuevo' => $punto->getAttribute($campo),
                    'masivo' => true,
                ]);
            }

            return ['aplicados' => $aplicados, 'desactivados' => $desactivados, 'omitidos' => $omitidos];
        });
    }

    private function cambiarActivo(Punto $punto, bool $activo, Request $request): void
    {
        $punto->update(['activo' => $activo]);

        AuditLog::registrar($activo ? 'punto_reactivado' : 'punto_desactivado', $request->user(), $request, [
            'punto_id' => $punto->id,
            'nombre' => $punto->nombre,
            'masivo' => true,
        ]);
    }

    /**
     * Motivos que impiden borrar cada punto. Los desvíos pertenecen a rutas, así
     * que un punto con desvíos asociados ya cuenta como «estuvo en una ruta».
     *
     * @param  array<int, int|string>  $puntoIds
     * @return array<int, list<string>>
     */
    private function historialDe(array $puntoIds): array
    {
        $fuentes = [
            'estuvo en rutas' => RutaPunto::query()->whereIn('punto_id', $puntoIds)->pluck('punto_id'),
            'tiene lecturas' => LecturaPunto::query()->whereIn('punto_id', $puntoIds)->distinct()->pluck('punto_id')
                ->merge(LecturaInvalida::query()->whereIn('punto_id', $puntoIds)->distinct()->pluck('punto_id')),
            'tiene una solicitud asociada' => SolicitudPunto::query()->whereIn('punto_creado_id', $puntoIds)->pluck('punto_creado_id'),
        ];

        $motivos = [];
        foreach ($fuentes as $motivo => $ids) {
            foreach ($ids->unique() as $id) {
                $motivos[(int) $id][] = $motivo;
            }
        }

        return $motivos;
    }
}
