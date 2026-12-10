<?php

namespace App\Services\Privacidad;

use App\Models\AuditLog;
use App\Models\CargaCombustible;
use App\Models\Chofer;
use App\Models\DesvioRuta;
use App\Models\NotificacionChofer;
use App\Models\Ruta;
use App\Models\SolicitudBorradoLicencia;
use App\Models\SolicitudPunto;
use App\Models\SolicitudReactivacionChofer;
use App\Models\TelemetriaGps;
use DateTimeInterface;

/**
 * Reúne todos los datos personales de un chofer en un documento
 * estructurado y legible por máquina: derechos de acceso y portabilidad
 * de la Ley 21.719.
 */
class ExportadorDeDatosDelTitular
{
    /**
     * @return array<string, mixed>
     */
    public function exportar(Chofer $chofer): array
    {
        $user = $chofer->user;

        return [
            'generado_en' => now()->toIso8601String(),
            'responsable' => config('privacidad.responsable'),
            'cuenta' => [
                'email' => $user->email,
                'rol' => $user->role,
                'activa' => $user->is_active,
                'creada_en' => $this->fecha($user->created_at),
                'password_cambiada_en' => $this->fecha($user->password_cambiada_en),
                'aviso_privacidad_version' => $user->aviso_privacidad_version,
                'aviso_privacidad_acusado_en' => $this->fecha($user->aviso_privacidad_acusado_en),
            ],
            'perfil' => [
                'nombre' => $chofer->nombre_cifrado,
                'telefono' => $chofer->telefono_cifrado,
                'rut' => 'No se almacena en claro: solo una huella irreversible para evitar duplicados.',
                'licencia_clase' => $chofer->licencia_clase,
                'licencia' => [
                    'estado' => $chofer->licencia_estado,
                    'archivo_nombre' => $chofer->licencia_archivo_nombre,
                    'archivo_sha256' => $chofer->licencia_archivo_sha256,
                    'subida_en' => $this->fecha($chofer->licencia_subida_en),
                    'verificada_en' => $this->fecha($chofer->licencia_verificada_en),
                    'rechazada_en' => $this->fecha($chofer->licencia_rechazada_en),
                    'motivo_rechazo' => $chofer->licencia_motivo_rechazo,
                ],
                'avatar' => $chofer->avatarResuelto(),
                'disponible' => $chofer->disponible,
                'desactivado_en' => $this->fecha($chofer->desactivado_en),
                'motivo_desactivacion' => $chofer->motivo_desactivacion,
                'creado_en' => $this->fecha($chofer->created_at),
            ],
            'rutas' => Ruta::query()->where('chofer_id', $chofer->id)->with('camion')->orderBy('id')->get()
                ->map(fn (Ruta $ruta): array => [
                    'id' => $ruta->id,
                    'fecha_programada' => $ruta->fecha_programada->toDateString(),
                    'estado' => $ruta->estado,
                    'camion_patente' => $ruta->camion?->patente,
                    'hora_inicio_real' => $this->fecha($ruta->hora_inicio_real),
                    'hora_termino_real' => $this->fecha($ruta->hora_termino_real),
                    'distancia_estimada_km' => (float) $ruta->distancia_estimada_km,
                    'distancia_real_km' => (float) $ruta->distancia_real_km,
                ])->all(),
            'telemetria_gps' => TelemetriaGps::query()->where('chofer_id', $chofer->id)->orderBy('capturado_en')->get()
                ->map(fn (TelemetriaGps $p): array => [
                    'ruta_id' => $p->ruta_id,
                    'latitud' => $p->latitud,
                    'longitud' => $p->longitud,
                    'velocidad_kmh' => $p->velocidad_kmh,
                    'precision_m' => $p->precision_m,
                    'capturado_en' => $this->fecha($p->capturado_en),
                ])->all(),
            'cargas_combustible' => CargaCombustible::query()->where('chofer_id', $chofer->id)->orderBy('cargada_en')->get()
                ->map(fn (CargaCombustible $c): array => [
                    'ruta_id' => $c->ruta_id,
                    'tipo' => $c->tipo,
                    'litros' => $c->litros,
                    'precio_litro' => $c->precio_litro,
                    'monto' => $c->monto,
                    'cargada_en' => $this->fecha($c->cargada_en),
                ])->all(),
            'desvios' => DesvioRuta::query()->where('chofer_id', $chofer->id)->orderBy('inicio_en')->get()
                ->map(fn (DesvioRuta $d): array => [
                    'ruta_id' => $d->ruta_id,
                    'inicio_en' => $this->fecha($d->inicio_en),
                    'fin_en' => $this->fecha($d->fin_en),
                    'distancia_m' => $d->distancia_m,
                    'motivo_codigo' => $d->motivo_codigo,
                    'motivo_texto' => $d->motivo_texto,
                ])->all(),
            'solicitudes_punto' => SolicitudPunto::query()->where('chofer_id', $chofer->id)->orderBy('id')->get()
                ->map(fn (SolicitudPunto $s): array => [
                    'nombre' => $s->nombre,
                    'direccion' => $s->direccion,
                    'latitud' => (float) $s->latitud,
                    'longitud' => (float) $s->longitud,
                    'observacion' => $s->observacion,
                    'estado' => $s->estado,
                    'creada_en' => $this->fecha($s->created_at),
                ])->all(),
            'solicitudes_borrado_licencia' => SolicitudBorradoLicencia::query()->where('chofer_id', $chofer->id)->orderBy('id')->get()
                ->map(fn (SolicitudBorradoLicencia $s): array => [
                    'motivo' => $s->motivo,
                    'estado' => $s->estado,
                    'respuesta_admin' => $s->respuesta_admin,
                    'creada_en' => $this->fecha($s->created_at),
                    'resuelta_en' => $this->fecha($s->resuelta_en),
                ])->all(),
            'solicitudes_reactivacion' => SolicitudReactivacionChofer::query()->where('chofer_id', $chofer->id)->orderBy('id')->get()
                ->map(fn (SolicitudReactivacionChofer $s): array => [
                    'motivo' => $s->motivo,
                    'estado' => $s->estado,
                    'motivo_rechazo' => $s->motivo_rechazo,
                    'creada_en' => $this->fecha($s->created_at),
                    'resuelta_en' => $this->fecha($s->resuelta_en),
                ])->all(),
            'notificaciones' => NotificacionChofer::query()->where('chofer_id', $chofer->id)->orderBy('id')->get()
                ->map(fn (NotificacionChofer $n): array => [
                    'tipo' => $n->tipo,
                    'titulo' => $n->titulo,
                    'mensaje' => $n->mensaje,
                    'creada_en' => $this->fecha($n->created_at),
                    'leida_en' => $this->fecha($n->leida_en),
                ])->all(),
            'registro_de_accesos' => AuditLog::query()->where('user_id', $user->id)->orderBy('id')->get()
                ->map(fn (AuditLog $a): array => [
                    'accion' => $a->accion,
                    'ip_address' => $a->ip_address,
                    'user_agent' => $a->user_agent,
                    'fecha' => $this->fecha($a->created_at),
                ])->all(),
        ];
    }

    private function fecha(mixed $valor): ?string
    {
        return $valor instanceof DateTimeInterface ? $valor->format(DateTimeInterface::ATOM) : (is_string($valor) ? $valor : null);
    }
}
