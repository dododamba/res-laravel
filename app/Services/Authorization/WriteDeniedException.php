<?php

namespace App\Services\Authorization;

use App\Http\Resources\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Refus d'écriture (SEC-004 / SEC-005). Rendue par Laravel avant les callbacks du handler :
 * enveloppe d'erreur gelée (§1.2) avec le statut et le code issus de la décision. Le motif fin
 * reste disponible côté serveur dans $decision->code.
 */
class WriteDeniedException extends RuntimeException
{
    public function __construct(public readonly WriteDecision $decision)
    {
        parent::__construct($decision->message);
    }

    public function render(Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            abort($this->decision->httpStatus(), $this->decision->message);
        }

        // §1.2 : `errors` par champ seulement pour 422 ; objet vide sinon.
        $errors = $this->decision->httpStatus() === 422 ? $this->decision->errors : [];

        return ApiError::make($request, $this->decision->httpStatus(), $this->decision->message, $errors, $this->decision->apiCode());
    }
}
