<?php

namespace App\Models;

use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $accion
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property array<string, mixed>|null $detalles
 * @property Carbon $created_at
 */
#[Fillable(['user_id', 'accion', 'ip_address', 'user_agent', 'detalles'])]
class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    const UPDATED_AT = null;

    /** @var array<int, string> Se guardan como `<clave>_huella`. */
    public const CLAVES_CORREO = ['email', 'email_anterior', 'email_nuevo'];

    /** @var array<int, string> Texto libre: se guarda solo si venía (`con_<clave>`). */
    public const CLAVES_TEXTO_LIBRE = ['motivo_rechazo', 'respuesta_admin', 'observacion'];

    /** @var array<int, string> No se guardan nunca. */
    public const CLAVES_PROHIBIDAS = ['archivo_nombre', 'archivo_nombre_anterior', 'telefono', 'rut', 'nombre_completo', 'password'];

    /** @var array<string, string> Acciones cuyo `motivo` es un código fijo: se renombra. */
    public const MOTIVO_COMO_CODIGO = ['failed_login' => 'causa', 'chofer_anonimizado' => 'motivo_codigo'];

    /** @var array<int, string> Acciones cuyo `motivo` no se refiere a una persona. */
    public const ACCIONES_CON_MOTIVO_NO_PERSONAL = ['camion_desactivado'];

    /**
     * Registra un evento con la IP y el user agent de la petición.
     *
     * @param  array<string, mixed>  $detalles
     */
    public static function registrar(string $accion, ?User $user, Request $request, array $detalles = []): self
    {
        $depurados = self::depurarDetalles($accion, $detalles);
        if ($depurados !== $detalles) {
            if (app()->runningUnitTests()) {
                throw new InvalidArgumentException("audit_logs.detalles de '{$accion}' trae datos personales: ".implode(', ', array_keys(array_diff_key($detalles, $depurados))));
            }
            Log::warning('Se quitaron datos personales de un registro de auditoría.', ['accion' => $accion]);
            $detalles = $depurados;
        }

        return self::create([
            'user_id' => $user?->id,
            'accion' => $accion,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'detalles' => $detalles ?: null,
        ]);
    }

    /**
     * Huella HMAC-SHA256 (con `APP_KEY`) de un valor normalizado: permite
     * comprobar si un registro corresponde a un correo conocido sin guardarlo.
     */
    public static function huella(string $valor): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($valor)), (string) config('app.key'));
    }

    /**
     * Quita de los detalles todo dato personal (Ley 21.719): los correos pasan
     * a huella y los textos libres a un indicador `con_<campo>`; el texto vive
     * en su tabla de origen y desaparece al anonimizar. `motivo` solo se
     * conserva cuando es un código o no se refiere a una persona.
     *
     * @param  array<string, mixed>  $detalles
     * @return array<string, mixed>
     */
    public static function depurarDetalles(string $accion, array $detalles): array
    {
        foreach (self::CLAVES_CORREO as $clave) {
            if (array_key_exists($clave, $detalles)) {
                $valor = $detalles[$clave];
                unset($detalles[$clave]);
                $detalles[$clave.'_huella'] = is_string($valor) && $valor !== '' ? self::huella($valor) : null;
            }
        }

        if (array_key_exists('motivo', $detalles)) {
            $renombre = self::MOTIVO_COMO_CODIGO[$accion] ?? null;
            if ($renombre !== null) {
                $detalles[$renombre] = $detalles['motivo'];
                unset($detalles['motivo']);
            } elseif (! in_array($accion, self::ACCIONES_CON_MOTIVO_NO_PERSONAL, true)) {
                $detalles = self::comoIndicador($detalles, 'motivo');
            }
        }

        foreach (self::CLAVES_TEXTO_LIBRE as $clave) {
            if (array_key_exists($clave, $detalles)) {
                $detalles = self::comoIndicador($detalles, $clave);
            }
        }

        foreach (self::CLAVES_PROHIBIDAS as $clave) {
            unset($detalles[$clave]);
        }

        return $detalles;
    }

    /**
     * @param  array<string, mixed>  $detalles
     * @return array<string, mixed>
     */
    private static function comoIndicador(array $detalles, string $clave): array
    {
        $valor = $detalles[$clave];
        unset($detalles[$clave]);
        $detalles['con_'.$clave] = is_string($valor) && trim($valor) !== '';

        return $detalles;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'detalles' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
