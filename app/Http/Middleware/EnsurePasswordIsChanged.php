<?php

namespace App\Http\Middleware;

use App\Http\Resources\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC-012 / DB-021 — changement de mot de passe forcé (API).
 *
 * Tant que `users.must_change_password` est vrai (compte agent créé ou mot de passe réinitialisé
 * par un administrateur), l'API ne répond qu'à : déconnexion, lecture du profil, mise à jour du
 * profil (changement de mot de passe). Toute autre route → 403 `password_change_required`.
 *
 * Le drapeau est remis à false ici, après une mise à jour du profil réussie dont le nouveau mot de
 * passe diffère de l'ancien (AuthApiController::updateProfile n'est pas modifié).
 */
class EnsurePasswordIsChanged
{
    public const CODE = 'password_change_required';

    /** Routes accessibles tant que le mot de passe n'a pas été changé. */
    public const ALLOWED_ROUTES = ['api.v1.auth.logout', 'api.v1.auth.profile', 'api.v1.auth.profile.update'];

    private const PROFILE_UPDATE_ROUTE = 'api.v1.auth.profile.update';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->must_change_password) {
            return $next($request);
        }

        $route = $request->route()?->getName();

        if (! in_array($route, self::ALLOWED_ROUTES, true)) {
            return ApiError::make(
                $request,
                403,
                'Vous devez changer votre mot de passe avant de continuer.',
                [],
                self::CODE
            );
        }

        $previousHash = $user->getAuthPassword();
        $response = $next($request);

        if ($route === self::PROFILE_UPDATE_ROUTE
            && $response->isSuccessful()
            && $request->filled('password')
            && $user->getAuthPassword() !== $previousHash
            && ! Hash::check((string) $request->input('password'), $previousHash)) {
            $user->forceFill(['must_change_password' => false])->save();
        }

        return $response;
    }
}
