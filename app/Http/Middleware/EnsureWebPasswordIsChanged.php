<?php

namespace App\Http\Middleware;

use App\Http\Resources\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC-028 — changement de mot de passe forcé, équivalent web d'EnsurePasswordIsChanged (API, SEC-012).
 *
 * Tant que `users.must_change_password` est vrai, le back-office n'autorise que : l'écran et
 * l'action de changement de mot de passe (paramètres du compte), la lecture de son propre profil
 * et la déconnexion. Toute autre requête :
 *  - navigation HTML → redirection vers l'écran de changement avec un message flash `warning` ;
 *  - requête JSON → 403, code `password_change_required` (même code que l'API).
 *
 * Ce middleware ne remet PAS le drapeau à false : c'est la responsabilité de l'action de mise à
 * jour du profil (ProfileController::update). À placer après `auth` et `account.active.web`.
 */
class EnsureWebPasswordIsChanged
{
    public const CODE = EnsurePasswordIsChanged::CODE;

    /** Route de l'écran de changement de mot de passe (GET /settings). */
    public const CHANGE_ROUTE = 'profile.edit';

    /** Routes accessibles tant que le mot de passe n'a pas été changé (noms réels de routes/web.php). */
    public const ALLOWED_ROUTES = ['profile.edit', 'profile.update', 'profile.show', 'logout'];

    public const MESSAGE = 'Vous devez changer votre mot de passe avant de continuer.';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->must_change_password) {
            return $next($request);
        }

        if (in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return ApiError::make($request, 403, self::MESSAGE, [], self::CODE);
        }

        return redirect()->route(self::CHANGE_ROUTE)->with('warning', self::MESSAGE);
    }
}
