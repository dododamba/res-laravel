<?php

namespace App\Http\Middleware;

use App\Enums\AgentStatut;
use App\Http\Resources\ApiError;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC-009 — un compte suspendu, inactif ou dont l'agent est suspendu/inactif perd l'accès API
 * immédiatement, même avec un jeton encore valide. Le jeton présenté est révoqué et la requête
 * reçoit 401 (code account_inactive) : le mobile le traite déjà comme une fin de session.
 *
 * Champs utilisés (aucune migration) : users.is_active, users.status, agents.statut.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! self::isAccountActive($user)) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }

            return ApiError::make(
                $request,
                401,
                'Votre compte est suspendu ou inactif. Veuillez contacter votre administrateur.',
                [],
                'account_inactive'
            );
        }

        return $next($request);
    }

    /**
     * Règle unique « compte actif » partagée par l'API, la session web (EnsureWebSessionIsActive)
     * et la connexion web (Auth/LoginController) — SEC-009, SEC-025.
     */
    public static function isAccountActive($user): bool
    {
        // Valeurs explicites seulement : un attribut non chargé n'est pas un refus.
        if ($user->is_active === false || $user->is_active === 0 || $user->is_active === '0') {
            return false;
        }

        if ($user->status !== null && $user->status !== 'active') {
            return false;
        }

        $statut = $user->agent?->statut;
        $value = $statut instanceof AgentStatut ? $statut->value : $statut;

        return ! in_array($value, [AgentStatut::SUSPENDU->value, AgentStatut::INACTIF->value], true);
    }
}
