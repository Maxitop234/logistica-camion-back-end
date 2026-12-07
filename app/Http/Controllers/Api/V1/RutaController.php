<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ruta\GenerarRutaRequest;
use App\Http\Requests\Ruta\SincronizarLoteRequest;
use App\Http\Resources\RutaResource;
use App\Models\AuditLog;
use App\Models\Camion;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\Ruta;
use App\Models\RutaPunto;
use App\Services\Desvios\DetectorDeDesvios;
use App\Services\GpsTelemetryService;
use App\Services\Iot\SimuladorDeSensores;
use App\Services\LimpiezaDeTelemetria;
use App\Services\OsmRouteOptimizerService;
use App\Services\Rutas\ActivadorDeRutaPendiente;
use App\Services\Rutas\AplicadorDeOrden;
use App\Services\Rutas\CreadorDeRutas;
use App\Services\Rutas\Extremo;
use App\Services\Rutas\RutaNoDisponible;
use App\Services\Rutas\SeleccionDePuntos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class RutaController extends Controller
{
    /**
     * @var array<int, string>
     */
    public const RELACIONES = ['camion', 'chofer', 'paradas.punto'];

    /**
     * Lista rutas filtrables por fecha, estado (uno o varios separados por coma), chofer o
     * camión (administrador), de la más reciente a la más antigua; `limite` acota la cantidad.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'fecha_programada' => ['nullable', 'date_format:Y-m-d'],
            'estado' => ['nullable', 'string', 'max:100'],
            'chofer_id' => ['nullable', 'integer'],
            'camion_id' => ['nullable', 'integer'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $query = Ruta::with(self::RELACIONES)->orderByDesc('fecha_programada')->orderByDesc('id');

        if (is_string($request->query('fecha_programada')) && $request->query('fecha_programada') !== '') {
            $query->whereDate('fecha_programada', $request->query('fecha_programada'));
        }
        if (is_string($request->query('estado')) && $request->query('estado') !== '') {
            $query->whereIn('estado', explode(',', $request->query('estado')));
        }
        if ($request->filled('chofer_id')) {
            $query->where('chofer_id', (int) $request->query('chofer_id'));
        }
        if ($request->filled('camion_id')) {
            $query->where('camion_id', (int) $request->query('camion_id'));
        }

        if ($request->filled('limite')) {
            $query->limit((int) $request->query('limite'));
        }

        return RutaResource::collection($query->get());
    }

    /**
     * Genera y persiste una ruta (pendiente de ubicación si debe salir desde el
     * GPS del chofer y no hay una posición reciente) optimizada con OSRM (respaldo local si falla)
     * incluyendo solo puntos activos en estado `alto` o `lleno`.
     */
    public function generar(GenerarRutaRequest $request, CreadorDeRutas $creador, SeleccionDePuntos $seleccion): JsonResponse
    {
        $datos = $request->validated();

        /** @var Camion $camion */
        $camion = Camion::findOrFail($datos['camion_id']);
        /** @var Chofer $chofer */
        $chofer = Chofer::with('user')->findOrFail($datos['chofer_id']);

        try {
            $creador->validarPareja($chofer, $camion);

            // Solo puntos listos que no estén ya en otra ruta activa de esa fecha.
            $listos = $creador->puntosDisponibles($datos['fecha_programada']);
            if ($listos->isEmpty()) {
                return response()->json([
                    'message' => 'No hay puntos para esa fecha: ninguno está en Alto o Lleno y ningún sector sin medición recolecta ese día.',
                ], 422);
            }

            $pedido = $seleccion->pedido($chofer, $datos);
            [$puntos] = $seleccion->resolver($listos, [$pedido]);
            // Dentro de la transacción la selección debe seguir siendo la misma.
            $confirmado = [...$pedido, 'punto_ids' => array_values($puntos->pluck('id')->all())];

            [$ruta] = $creador->crear(
                [[
                    'chofer' => $chofer,
                    'camion' => $camion,
                    'puntos' => $puntos,
                    'origen' => $datos['origen'] ?? null,
                    'destino' => $datos['destino'] ?? null,
                ]],
                $datos['fecha_programada'],
                $request->user(),
                $pedido['manual'] || $pedido['cantidad'] === null
                    ? null
                    : static fn (Collection $disponibles): array => $seleccion->resolver($disponibles, [$confirmado]),
            );
        } catch (RutaNoDisponible $e) {
            return response()->json(['message' => $e->getMessage()], $e->estado);
        }

        return (new RutaResource($ruta->load(self::RELACIONES)))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Rutas pendientes que el GPS del chofer generó en las últimas 24 h (aviso
     * para el administrador).
     */
    public function avisos(): AnonymousResourceCollection
    {
        return RutaResource::collection(
            Ruta::with(['camion', 'chofer'])
                ->where('activada_en', '>=', now()->subDay())
                ->orderByDesc('activada_en')
                ->limit(20)
                ->get(),
        );
    }

    /**
     * Fija a mano el origen de una ruta pendiente de ubicación y la calcula.
     */
    public function elegirOrigen(Request $request, Ruta $ruta, ActivadorDeRutaPendiente $activador): RutaResource|JsonResponse
    {
        $datos = $request->validate([
            'latitud' => ['required', 'numeric', 'between:-90,90'],
            'longitud' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $origen = Extremo::manual((float) $datos['latitud'], (float) $datos['longitud']);
        if ($ruta->estado !== Ruta::ESTADO_PENDIENTE_UBICACION || ! $activador->activar($ruta, $origen, $request->user())) {
            return response()->json(['message' => 'La ruta ya no está pendiente de ubicación.'], 409);
        }

        return new RutaResource($ruta->fresh()->load(self::RELACIONES));
    }

    /**
     * Cancela una ruta pendiente, planificada o en curso (administrador). Las paradas ya recolectadas se
     * conservan; las pendientes quedan libres para futuras rutas y el camión vuelve a disponible.
     */
    public function cancelar(Request $request, Ruta $ruta): RutaResource|JsonResponse
    {
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'motivo.required' => 'Indica el motivo de la cancelación.',
            'motivo.min' => 'El motivo debe tener al menos 3 caracteres.',
        ]);

        $cancelada = DB::transaction(function () use ($ruta, $datos, $request): bool {
            $bloqueada = Ruta::whereKey($ruta->id)->lockForUpdate()->first();
            if (! $bloqueada instanceof Ruta
                || ! in_array($bloqueada->estado, Ruta::ESTADOS_ACTIVOS, true)) {
                return false;
            }

            $estabaEnCurso = $bloqueada->estado === Ruta::ESTADO_EN_CURSO;

            $bloqueada->update([
                'estado' => Ruta::ESTADO_CANCELADA,
                'motivo_cancelacion' => trim($datos['motivo']),
                'cancelada_en' => now(),
                'cancelada_por_admin_id' => $request->user()?->administrador?->id,
                'hora_termino_real' => $estabaEnCurso ? now() : null,
            ]);

            // Solo libera el camión si esta ruta lo tenía en_ruta (no pisa mantenimiento ni inactivo).
            Camion::whereKey($bloqueada->camion_id)
                ->where('estado_operativo', 'en_ruta')
                ->update(['estado_operativo' => 'disponible']);

            AuditLog::registrar('ruta_cancelada', $request->user(), $request, [
                'ruta_id' => $bloqueada->id,
                'camion_id' => $bloqueada->camion_id,
                'chofer_id' => $bloqueada->chofer_id,
                'estaba_en_curso' => $estabaEnCurso,
                'paradas_recolectadas' => $bloqueada->paradas()->where('estado_parada', RutaPunto::ESTADO_RECOLECTADO)->count(),
                'paradas_liberadas' => $bloqueada->paradas()->where('estado_parada', RutaPunto::ESTADO_PENDIENTE)->count(),
            ]);

            return true;
        });

        if (! $cancelada) {
            return response()->json([
                'message' => 'Solo se pueden cancelar rutas pendientes, planificadas o en curso.',
            ], 409);
        }

        return new RutaResource($ruta->fresh()->load(self::RELACIONES));
    }

    /**
     * Devuelve la ruta activa (`en_curso`, `planificada` o `pendiente_ubicacion`) del chofer autenticado, o `data: null`.
     */
    public function rutaActiva(Request $request): JsonResponse|RutaResource
    {
        $chofer = $request->user()?->chofer()->first();
        if (! $chofer instanceof Chofer) {
            return response()->json(['data' => null]);
        }

        $ruta = Ruta::with(self::RELACIONES)
            ->where('chofer_id', $chofer->id)
            ->whereIn('estado', Ruta::ESTADOS_ACTIVOS)
            ->orderByRaw('CASE WHEN estado = ? THEN 0 ELSE 1 END', [Ruta::ESTADO_EN_CURSO])
            ->orderByDesc('fecha_programada')
            ->orderByDesc('id')
            ->first();

        if (! $ruta instanceof Ruta) {
            // Aviso para el chofer: la última ruta que el administrador canceló en las últimas 24 h.
            $cancelada = Ruta::where('chofer_id', $chofer->id)
                ->where('estado', Ruta::ESTADO_CANCELADA)
                ->where('cancelada_en', '>=', now()->subDay())
                ->orderByDesc('cancelada_en')
                ->first();

            return response()->json([
                'data' => null,
                'cancelada' => $cancelada instanceof Ruta ? [
                    'id' => $cancelada->id,
                    'motivo' => $cancelada->motivo_cancelacion,
                    'cancelada_en' => $cancelada->cancelada_en?->toIso8601String(),
                ] : null,
            ]);
        }

        return new RutaResource($ruta);
    }

    /**
     * Inicia una ruta planificada del chofer autenticado. El orden de visita se
     * decide en este momento: primero la parada más cercana al chofer y luego por
     * cercanía (ver `OsmRouteOptimizerService::ordenarPorCercania`), terminando
     * en el destino de la ruta. Un origen elegido a mano por el administrador se
     * respeta; si no, se usa la posición que envía la app al iniciar, la última
     * posición GPS reciente, el origen guardado y, en último caso, la planta.
     */
    public function iniciar(
        Request $request,
        Ruta $ruta,
        OsmRouteOptimizerService $optimizer,
        GpsTelemetryService $gpsService,
    ): RutaResource|JsonResponse {
        $chofer = $request->user()?->chofer()->first();
        if (! $chofer instanceof Chofer || $ruta->chofer_id !== $chofer->id) {
            return response()->json(['message' => 'No tienes permiso para iniciar esta ruta.'], 403);
        }

        $datos = $request->validate([
            'latitud' => ['nullable', 'required_with:longitud', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'required_with:latitud', 'numeric', 'between:-180,180'],
        ]);

        if ($ruta->estado === Ruta::ESTADO_PENDIENTE_UBICACION) {
            return response()->json(['message' => 'Activa tu GPS para generar tu ruta antes de iniciarla.'], 422);
        }

        if ($ruta->estado !== Ruta::ESTADO_PLANIFICADA) {
            return response()->json(['message' => 'Solo se pueden iniciar rutas en estado planificada.'], 422);
        }

        if ($ruta->camion?->estado_operativo !== 'disponible') {
            return response()->json(['message' => 'El camión de esta ruta no está disponible. Avisa al administrador.'], 422);
        }

        $guardado = isset($ruta->origen_latitud, $ruta->origen_longitud);
        $usado = null;
        if ($guardado && $ruta->origen_tipo === Extremo::MANUAL) {
            [$origenLat, $origenLng, $origen] = [$ruta->origen_latitud, $ruta->origen_longitud, 'origen_manual'];
        } elseif (isset($datos['latitud'], $datos['longitud'])) {
            $usado = Extremo::gps((float) $datos['latitud'], (float) $datos['longitud']);
            [$origenLat, $origenLng, $origen] = [$usado->latitud, $usado->longitud, 'posicion_al_iniciar'];
        } elseif (($reciente = $gpsService->posicionReciente($chofer)) !== null) {
            $usado = Extremo::gps($reciente->latitud, $reciente->longitud);
            [$origenLat, $origenLng, $origen] = [$usado->latitud, $usado->longitud, 'ultima_posicion_gps'];
        } elseif ($guardado) {
            [$origenLat, $origenLng, $origen] = [$ruta->origen_latitud, $ruta->origen_longitud, 'origen_de_la_ruta'];
        } else {
            $usado = Extremo::planta();
            [$origenLat, $origenLng, $origen] = [$usado->latitud, $usado->longitud, 'planta'];
        }
        $destino = $ruta->destino();

        // Fuera de la transacción: OSRM puede tardar y no debe retener bloqueos.
        $paradas = $ruta->paradas()->with('punto')->get();
        $ordenamiento = $optimizer->ordenarPorCercania(
            $paradas->map(fn (RutaPunto $p): Punto => $p->punto)->values(),
            $origenLat,
            $origenLng,
            now(),
            $destino->latitud,
            $destino->longitud,
        );

        $iniciada = DB::transaction(function () use ($ruta, $request, $ordenamiento, $origen, $usado, $destino): bool {
            $bloqueada = Ruta::whereKey($ruta->id)->lockForUpdate()->first();
            if (! $bloqueada instanceof Ruta || $bloqueada->estado !== Ruta::ESTADO_PLANIFICADA) {
                return false;
            }

            AplicadorDeOrden::aplicar($bloqueada, $ordenamiento['paradas']);

            $bloqueada->update([
                'estado' => Ruta::ESTADO_EN_CURSO,
                'hora_inicio_real' => now(),
                'distancia_estimada_km' => $ordenamiento['distancia_km'],
                'duracion_estimada_min' => $ordenamiento['duracion_min'],
                'encoded_polyline' => $ordenamiento['encoded_polyline'],
                ...$usado?->columnas('origen') ?? [],
                ...$destino->columnas('destino'),
            ]);

            $bloqueada->camion()->update(['estado_operativo' => 'en_ruta']);

            AuditLog::registrar('ruta_iniciada', $request->user(), $request, [
                'ruta_id' => $bloqueada->id,
                'camion_id' => $bloqueada->camion_id,
                'orden_desde' => $origen,
                'fuente_ruteo' => $ordenamiento['fuente'],
            ]);

            return true;
        });

        if (! $iniciada) {
            return response()->json(['message' => 'Solo se pueden iniciar rutas en estado planificada.'], 422);
        }

        return new RutaResource($ruta->fresh()->load(self::RELACIONES));
    }

    /**
     * Sincroniza un lote de recolecciones (idempotente por `sync_uuid`).
     */
    public function sincronizarLote(SincronizarLoteRequest $request, Ruta $ruta): RutaResource|JsonResponse
    {
        $chofer = $request->user()?->chofer()->first();
        if (! $chofer instanceof Chofer || $ruta->chofer_id !== $chofer->id) {
            return response()->json(['message' => 'No tienes permiso para registrar recolecciones en esta ruta.'], 403);
        }

        // Una ruta cancelada sigue aceptando lo que el chofer ya había recolectado sin señal.
        if (! in_array($ruta->estado, [Ruta::ESTADO_EN_CURSO, Ruta::ESTADO_CANCELADA], true)) {
            return response()->json(['message' => 'La ruta debe estar en curso para registrar recolecciones.'], 422);
        }

        $recolecciones = $request->validated('recolecciones');

        $vaciados = [];

        DB::transaction(function () use ($ruta, $recolecciones, &$vaciados): void {
            foreach ($recolecciones as $item) {
                $yaRegistrado = RutaPunto::where('sync_uuid', $item['sync_uuid'])->exists();
                if ($yaRegistrado) {
                    continue;
                }

                $parada = $ruta->paradas()
                    ->with('punto')
                    ->where('punto_id', $item['punto_id'])
                    ->first();

                if (! $parada instanceof RutaPunto || $parada->estado_parada === RutaPunto::ESTADO_RECOLECTADO) {
                    continue;
                }

                // Captura el % de llenado real justo antes de vaciar el punto (KPI 4);
                // null si el punto nunca fue medido (ADR-0013).
                $porcentajeAlVaciar = $parada->punto instanceof Punto && $parada->punto->porcentaje_llenado !== null
                    ? (int) $parada->punto->porcentaje_llenado
                    : null;

                $parada->update([
                    'estado_parada' => RutaPunto::ESTADO_RECOLECTADO,
                    'porcentaje_llenado_al_vaciar' => $porcentajeAlVaciar,
                    'hora_real_recoleccion' => Carbon::parse($item['hora_real_recoleccion']),
                    'sync_uuid' => $item['sync_uuid'],
                    'sincronizado_offline' => true,
                    'observaciones' => $item['observaciones'] ?? null,
                ]);

                // Vía el modelo, para recalcular la vigencia del estado (ADR-0013).
                $parada->punto?->update([
                    'estado_llenado' => Punto::ESTADO_VACIO,
                    'porcentaje_llenado' => 0,
                    'origen_actualizacion' => Punto::ORIGEN_RECOLECCION,
                    'ultima_actualizacion_estado' => now(),
                ]);
                if ($parada->punto instanceof Punto) {
                    $vaciados[] = $parada->punto;
                }
            }
        });

        // Demo: el sensor simulado del punto reporta el contenedor vacío, como uno real.
        foreach ($vaciados as $punto) {
            app(SimuladorDeSensores::class)->reportarVaciado($punto);
        }

        return new RutaResource($ruta->fresh()->load(self::RELACIONES));
    }

    /**
     * Finaliza una ruta en curso y devuelve el camión a estado disponible.
     */
    public function finalizar(Request $request, Ruta $ruta, GpsTelemetryService $gpsService, DetectorDeDesvios $detector, LimpiezaDeTelemetria $limpieza): RutaResource|JsonResponse
    {
        $chofer = $request->user()?->chofer()->first();
        if (! $chofer instanceof Chofer || $ruta->chofer_id !== $chofer->id) {
            return response()->json(['message' => 'No tienes permiso para finalizar esta ruta.'], 403);
        }

        if ($ruta->estado !== Ruta::ESTADO_EN_CURSO) {
            return response()->json(['message' => 'Solo se pueden finalizar rutas en curso.'], 422);
        }

        DB::transaction(function () use ($ruta, $request, $gpsService): void {
            $distanciaRealKm = $gpsService->recalcularDistanciaReal($ruta);

            $ruta->update([
                'estado' => Ruta::ESTADO_COMPLETADA,
                'hora_termino_real' => now(),
                'distancia_real_km' => $distanciaRealKm,
            ]);

            $ruta->camion()->update(['estado_operativo' => 'disponible']);

            AuditLog::registrar('ruta_finalizada', $request->user(), $request, [
                'ruta_id' => $ruta->id,
                'camion_id' => $ruta->camion_id,
                'distancia_real_km' => $distanciaRealKm,
            ]);
        });

        // Guarda los tramos en que el camión se salió de lo planificado; un fallo aquí no debe impedir cerrar la ruta.
        try {
            $detector->detectar($ruta->fresh());
        } catch (Throwable $e) {
            report($e);
        }

        $limpieza->limpiezaLiviana();

        return new RutaResource($ruta->fresh()->load(self::RELACIONES));
    }
}
