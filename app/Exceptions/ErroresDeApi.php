<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Respuestas de error de la API aptas para el usuario: nunca excepciones, SQL,
 * nombres de clases ni trazas. El detalle queda solo en los logs del servidor
 * (Laravel reporta la excepción antes de responder).
 */
class ErroresDeApi
{
    public const GENERAL = 'No pudimos completar la acción. Intenta de nuevo.';

    private const POR_ESTADO = [
        401 => 'Tu sesión no es válida. Inicia sesión de nuevo.',
        403 => 'No tienes permiso para esta acción.',
        404 => 'No encontramos lo que buscas.',
        413 => 'El archivo es demasiado grande.',
        429 => 'Demasiados intentos. Espera un momento y vuelve a intentar.',
    ];

    /**
     * `null` deja la respuesta por defecto (validación y respuestas ya armadas).
     */
    public static function responder(Throwable $e): ?JsonResponse
    {
        if ($e instanceof ValidationException || $e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof AuthenticationException) {
            return response()->json(['message' => self::POR_ESTADO[401]], 401);
        }

        if (! $e instanceof HttpExceptionInterface) {
            return response()->json(['message' => self::GENERAL], 500);
        }

        $estado = $e->getStatusCode();
        // Un abort() propio no trae excepción previa y conserva su mensaje en español.
        $propio = $estado < 500 && $e->getPrevious() === null && ! self::esDelFramework($e->getMessage());

        return response()->json(
            ['message' => $propio ? $e->getMessage() : (self::POR_ESTADO[$estado] ?? self::GENERAL)],
            $estado,
            $e->getHeaders(),
        );
    }

    private static function esDelFramework(string $mensaje): bool
    {
        return $mensaje === ''
            || preg_match('/^(The |This |Too Many|No query results|Unauthenticated|Forbidden|Not Found|Unauthorized|Invalid signature)/', $mensaje) === 1;
    }
}
