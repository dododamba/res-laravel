<?php

namespace App\Http\Resources;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Enveloppe d'erreur unique de l'API v1 (contrat gelé DEC-012, ref/API_CONTRACT.md §1.1).
 *
 *   { success:false, status:"error", message, errors:{champ:[...]}|{}, code, requestId }
 *
 * - `message` est toujours un texte destiné à l'utilisateur : jamais de message d'exception
 *   interne, de SQL ni de chemin (SEC-013), sauf la clé `debug` ajoutée quand APP_DEBUG=true.
 * - `code` est un identifiant machine stable (voir codes()).
 */
class ApiError
{
    public const CODES = [
        400 => 'bad_request',
        401 => 'unauthenticated',
        403 => 'forbidden',
        404 => 'not_found',
        405 => 'method_not_allowed',
        409 => 'conflict',
        413 => 'payload_too_large',
        419 => 'session_expired',
        422 => 'validation_failed',
        429 => 'too_many_requests',
        500 => 'server_error',
        503 => 'service_unavailable',
    ];

    public static function requestId(Request $request): string
    {
        $id = $request->attributes->get('request_id');
        if (! $id) {
            $id = 'req_'.Str::lower((string) Str::ulid());
            $request->attributes->set('request_id', $id);
        }

        return $id;
    }

    public static function make(
        Request $request,
        int $status,
        string $message,
        array $errors = [],
        ?string $code = null,
        array $headers = [],
        ?Throwable $debug = null,
    ): JsonResponse {
        $payload = [
            'success' => false,
            'status' => 'error',
            'message' => $message,
            'errors' => (object) $errors,
            'code' => $code ?? (self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'http_error')),
            'requestId' => self::requestId($request),
        ];

        if ($debug && config('app.debug')) {
            $payload['debug'] = [
                'exception' => get_class($debug),
                'message' => $debug->getMessage(),
                'file' => $debug->getFile(),
                'line' => $debug->getLine(),
            ];
        }

        return response()->json($payload, $status, $headers);
    }

    /**
     * Convertit une exception en réponse d'API. Renvoie null pour laisser Laravel répondre
     * (réponse déjà construite par l'application).
     */
    public static function fromThrowable(Throwable $e, Request $request): ?JsonResponse
    {
        if ($e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof ValidationException) {
            return self::make($request, $e->status, 'Les données transmises sont invalides.', $e->errors(), 'validation_failed');
        }

        if ($e instanceof AuthenticationException) {
            return self::make($request, 401, 'Non authentifié. Veuillez vous reconnecter.', [], 'unauthenticated');
        }

        if ($e instanceof UniqueConstraintViolationException) {
            return self::make($request, 409, 'Conflit : cette ressource existe déjà.', [], 'conflict', [], $e);
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $message = match ($status) {
                403 => 'Action non autorisée.',
                404 => 'Ressource introuvable.',
                405 => 'Méthode non autorisée pour cette ressource.',
                429 => 'Trop de requêtes. Veuillez réessayer plus tard.',
                default => $status >= 500
                    ? 'Erreur interne du serveur.'
                    : (Response::$statusTexts[$status] ?? 'Requête refusée.'),
            };

            return self::make($request, $status, $message, [], null, $e->getHeaders(), $e);
        }

        return self::make($request, 500, 'Erreur interne du serveur.', [], 'server_error', [], $e);
    }
}
