<?php

namespace App\Exceptions;

use App\Http\Resources\ApiError;
use Illuminate\Http\Request;
use RuntimeException;

/** Refus d'une règle métier d'affectation. Le message est destiné à l'utilisateur. */
class AssignmentException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly string $champ = 'affectation', public readonly string $codeMetier = 'assignment_refused')
    {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return true; // refus attendu : rien à journaliser comme erreur
    }

    public function render(Request $request)
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return ApiError::make($request, $this->status, $this->getMessage(), [$this->champ => [$this->getMessage()]], $this->codeMetier);
        }

        return back()->withInput()->withErrors([$this->champ => $this->getMessage()])->with('error', $this->getMessage());
    }
}
