<?php

namespace App\Services\Privacidad;

use App\Models\AuditLog;
use App\Models\Chofer;
use App\Models\DesvioRuta;
use App\Models\LicenciaArchivo;
use App\Models\NotificacionChofer;
use App\Models\SolicitudBorradoLicencia;
use App\Models\SolicitudPunto;
use App\Models\SolicitudReactivacionChofer;
use App\Models\TelemetriaGps;
use App\Models\User;
use App\Services\Cuentas\GestorDeCuentas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Supresión de los datos personales de un chofer (Ley 21.719) sin romper
 * los indicadores: las rutas, recolecciones y cargas de combustible quedan,
 * pero ya no se pueden asociar a una persona. Es irreversible.
 *
 * Se borran la traza GPS, el PDF de la licencia, las notificaciones y las
 * solicitudes con texto libre; se reemplazan el nombre, el teléfono, el
 * RUT y el correo; y la cuenta queda sin acceso. `audit_logs` es inmutable
 * y no guarda datos personales en `detalles`, así que se conserva.
 */
class AnonimizadorDeChofer
{
    public const MOTIVOS = ['solicitud_titular', 'fin_relacion_laboral', 'otro'];

    public function __construct(private readonly GestorDeCuentas $cuentas) {}

    public function anonimizar(Chofer $chofer, User $admin, string $motivo, Request $request): void
    {
        DB::transaction(function () use ($chofer, $admin, $motivo, $request): void {
            $user = $chofer->user;

            TelemetriaGps::query()->where('chofer_id', $chofer->id)->delete();
            LicenciaArchivo::query()->where('chofer_id', $chofer->id)->delete();
            NotificacionChofer::query()->where('chofer_id', $chofer->id)->delete();
            SolicitudBorradoLicencia::query()->where('chofer_id', $chofer->id)->delete();
            SolicitudReactivacionChofer::query()->where('chofer_id', $chofer->id)->delete();
            SolicitudPunto::query()->where('chofer_id', $chofer->id)->update(['observacion' => null]);
            DesvioRuta::query()->where('chofer_id', $chofer->id)->update(['motivo_texto' => null]);

            $chofer->camionActual()->update(['chofer_actual_id' => null]);

            $chofer->update([
                'nombre_cifrado' => 'Chofer anonimizado',
                'telefono_cifrado' => null,
                'rut_hash' => 'anonimizado:'.$chofer->id,
                'licencia_clase' => null,
                'licencia_estado' => Chofer::LICENCIA_PENDIENTE,
                'licencia_archivo_path' => null,
                'licencia_archivo_nombre' => null,
                'licencia_archivo_sha256' => null,
                'licencia_subida_en' => null,
                'licencia_verificada_por_user_id' => null,
                'licencia_verificada_en' => null,
                'licencia_borrado_habilitado' => false,
                'licencia_motivo_rechazo' => null,
                'licencia_rechazada_por_user_id' => null,
                'licencia_rechazada_en' => null,
                'motivo_desactivacion' => null,
                'disponible' => false,
                'avatar_config' => null,
                'anonimizado_en' => now(),
            ]);

            $this->cuentas->revocarTokens($user);
            DB::table('passkeys')->where('user_id', $user->id)->delete();
            $user->forceFill([
                'name' => 'Chofer',
                'email' => "chofer-anonimizado-{$user->id}@anonimizado.invalid",
                'password' => $this->cuentas->generarPassword(),
                'is_active' => false,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'remember_token' => null,
            ])->save();

            AuditLog::registrar('chofer_anonimizado', $admin, $request, [
                'chofer_id' => $chofer->id,
                'motivo_codigo' => $motivo,
            ]);
        });
    }
}
