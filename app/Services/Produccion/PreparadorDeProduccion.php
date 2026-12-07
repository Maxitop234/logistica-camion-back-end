<?php

namespace App\Services\Produccion;

use App\Models\Administrador;
use App\Models\Chofer;
use App\Models\Punto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deja la base en el estado de un ambiente real: tres cuentas (un
 * administrador y dos choferes recién creados), solo los puntos reales sin
 * medición, y ningún historial, sensor, camión ni dato de demostración.
 * Conserva sectores (con su calendario), migraciones y la ubicación de la planta.
 *
 * Las tres cuentas son de uso interno del proyecto, con datos ficticios pero
 * válidos y la misma contraseña (que llega como parámetro, nunca desde un
 * archivo del repositorio) y sin cambio obligatorio. Es idempotente: una
 * segunda ejecución las encuentra, restablece su contraseña y vuelve a vaciar
 * el historial.
 */
class PreparadorDeProduccion
{
    public const CORREO_ADMIN = 'admin@ecoruta.cl';

    /** @var list<string> */
    public const CORREOS_CHOFERES = ['nelson.ponce@ecoruta.cl', 'maximiliano.gonzalez@ecoruta.cl'];

    public const NOMBRE_ADMIN = 'Administrador EcoRuta';

    public const LARGO_MINIMO_PASSWORD = 10;

    /**
     * Choferes de uso interno: correo => nombre, RUT y teléfono ficticios pero con formato válido.
     *
     * @var array<string, array{nombre: string, rut: string, telefono: string}>
     */
    private const CHOFERES = [
        'nelson.ponce@ecoruta.cl' => ['nombre' => 'Nelson Ponce', 'rut' => '11.111.111-1', 'telefono' => '+56 9 1111 1111'],
        'maximiliano.gonzalez@ecoruta.cl' => ['nombre' => 'Maximiliano González', 'rut' => '22.222.222-2', 'telefono' => '+56 9 2222 2222'],
    ];

    /**
     * Tablas que se vacían por completo (historial, sensores, camiones, sesiones y cachés).
     *
     * @var list<string>
     */
    private const VACIAR = [
        'audit_logs', 'cache', 'cache_locks', 'camion_arriendos', 'camiones', 'cargas_combustible',
        'codigos_vinculacion', 'desvios_ruta', 'dispositivos', 'failed_jobs', 'job_batches', 'jobs',
        'lecturas_invalidas', 'lecturas_puntos', 'licencias_archivos', 'notificaciones_chofer', 'parametros_operativos',
        'passkeys', 'password_reset_tokens', 'personal_access_tokens', 'proyecciones_flota',
        'puntos_por_ubicar', 'ruta_puntos', 'rutas', 'sessions', 'solicitudes_borrado_licencia',
        'solicitudes_punto', 'solicitudes_reactivacion_chofer', 'telemetria_gps',
    ];

    /**
     * Tablas que se conservan o se reconstruyen.
     *
     * @var list<string>
     */
    private const CONSERVAR = ['administradores', 'choferes', 'migrations', 'puntos', 'sectores', 'spatial_ref_sys', 'users'];

    /**
     * Filas de cada tabla (para mostrar antes y después).
     *
     * @return array<string, int>
     */
    public function conteos(): array
    {
        $conteos = [];
        foreach ($this->tablas() as $tabla) {
            if ($tabla !== 'spatial_ref_sys') {
                $conteos[$tabla] = DB::table($tabla)->count();
            }
        }

        return $conteos;
    }

    /**
     * Puntos que no vienen de la fuente real (sin código externo de la georreferenciación).
     *
     * @return list<string>
     */
    public function puntosNoReales(): array
    {
        $lineas = [];
        foreach (Punto::whereNull('codigo_externo')->orderBy('id')->pluck('nombre', 'id') as $id => $nombre) {
            $lineas[] = "#{$id} {$nombre}";
        }

        return $lineas;
    }

    public function ejecutar(string $password): void
    {
        if (mb_strlen($password) < self::LARGO_MINIMO_PASSWORD) {
            throw new RuntimeException('La contraseña debe tener al menos '.self::LARGO_MINIMO_PASSWORD.' caracteres.');
        }

        $desconocidas = array_diff($this->tablas(), self::VACIAR, self::CONSERVAR);
        if ($desconocidas !== []) {
            throw new RuntimeException('Hay tablas sin clasificar en el preparador: '.implode(', ', $desconocidas));
        }
        DB::transaction(function () use ($password): void {
            $tablas = implode(', ', array_map(fn (string $t): string => '"'.$t.'"', self::VACIAR));
            DB::statement("TRUNCATE {$tablas} RESTART IDENTITY");

            $conservadas = [self::CORREO_ADMIN, ...self::CORREOS_CHOFERES];
            $sobrantes = User::whereNotIn('email', $conservadas)->pluck('id');
            Chofer::whereIn('user_id', $sobrantes)->delete();
            Administrador::whereIn('user_id', $sobrantes)->delete();
            User::whereIn('id', $sobrantes)->delete();

            Punto::whereNull('codigo_externo')->delete();
            Punto::query()->update([
                'estado_llenado' => null,
                'porcentaje_llenado' => null,
                'peso_actual_kg' => null,
                'ultima_actualizacion_estado' => null,
                'estado_vigente_hasta' => null,
                'origen_actualizacion' => null,
                'sensor_codigo' => null,
                'sensor_token_hash' => null,
                'bateria_voltaje' => null,
                'ultimo_heartbeat_iot' => null,
            ]);

            $this->cuentaAdministrador($password);
            foreach (self::CHOFERES as $correo => $datos) {
                $this->cuentaChofer($correo, $datos, $password);
            }
        });

        Storage::disk('local')->deleteDirectory('licencias');
    }

    private function cuentaAdministrador(string $password): void
    {
        $user = User::firstOrNew(['email' => self::CORREO_ADMIN]);
        $this->fijarCuenta($user, $password, ['name' => User::NOMBRE_GENERICO_ADMIN, 'role' => 'administrador']);

        Administrador::updateOrCreate(['user_id' => $user->id], [
            'nombre_completo' => self::NOMBRE_ADMIN,
            'cargo' => 'Administración General',
            'telefono' => null,
        ]);
    }

    /**
     * @param  array{nombre: string, rut: string, telefono: string}  $datos
     */
    private function cuentaChofer(string $correo, array $datos, string $password): void
    {
        $user = User::firstOrNew(['email' => $correo]);
        $this->fijarCuenta($user, $password, ['name' => 'Chofer', 'role' => 'chofer']);

        $recienCreado = [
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
            'desactivado_en' => null,
            'desactivado_por_user_id' => null,
            'ciclo_desactivacion' => 0,
            'disponible' => true,
            'avatar_config' => null,
        ];

        $identidad = [
            'nombre_cifrado' => $datos['nombre'],
            'rut_hash' => Chofer::hashRut($datos['rut']),
            'telefono_cifrado' => $datos['telefono'],
        ];

        $chofer = $user->chofer;
        if ($chofer === null) {
            $user->chofer()->create([...$recienCreado, ...$identidad]);
        } else {
            $chofer->forceFill([...$recienCreado, ...$identidad])->save();
        }
    }

    /**
     * Cuenta activa, sin marca de demostración ni verificación en dos pasos,
     * con la contraseña dada y sin cambio obligatorio.
     *
     * @param  array<string, string>  $atributos
     */
    private function fijarCuenta(User $user, string $password, array $atributos): void
    {
        $user->forceFill([
            ...$atributos,
            'is_active' => true,
            'cuenta_protegida' => false,
            'debe_cambiar_password' => false,
            'password' => $password,
            'password_cambiada_en' => now(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'remember_token' => null,
        ]);
        $user->save();
    }

    /**
     * @return list<string>
     */
    private function tablas(): array
    {
        $tablas = [];
        foreach (DB::table('pg_tables')->where('schemaname', DB::raw('current_schema()'))->orderBy('tablename')->pluck('tablename') as $tabla) {
            $tablas[] = (string) $tabla;
        }

        return $tablas;
    }
}
