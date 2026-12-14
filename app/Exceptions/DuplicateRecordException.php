<?php

namespace App\Exceptions;

use App\Http\Resources\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Doublon métier détecté par l'application (même ménage, même habitation, RCCM/NIF déjà
 * enregistré…). Son message est rédigé pour l'utilisateur : il peut être affiché tel quel.
 *
 * Sur l'API : 409 `conflict` dans l'enveloppe d'erreur unique (contrat gelé, DEC-012).
 * Ailleurs : rendu par défaut de Laravel. BE-007.
 */
class DuplicateRecordException extends RuntimeException
{
    public function render(Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        return ApiError::make($request, 409, $this->getMessage(), [], 'conflict');
    }

    /** Un doublon n'est pas une erreur technique : pas de trace dans le journal d'erreurs. */
    public function report(): bool
    {
        return true;
    }
}
