<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * SEC-025 — équivalent web d'EnsureAccountIsActive : à chaque requête du back-office, un compte
 * devenu inactif/suspendu (utilisateur, ou agent lié suspendu/inactif) perd sa session
 * immédiatement : déconnexion, invalidation de la session, retour à l'écran de connexion.
 */
class EnsureWebSessionIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! EnsureAccountIsActive::isAccountActive($user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $message = 'Votre compte est suspendu ou inactif. Veuillez contacter votre administrateur.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 401);
            }

            return redirect()->route('login')->withErrors(['email' => $message]);
        }

        return $next($request);
    }
}
