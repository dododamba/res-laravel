<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Réserve une route aux administrateurs (ROLE_ADMIN, ROLE_SUPER_ADMIN).
 * Comparaison EXACTE sur le slug du rôle (plus de LIKE sur le libellé, SEC-020/SEC-003).
 * Réponse 403 au format de l'enveloppe d'erreur gelée (DEC-012).
 */
class AdminApiMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $isAdmin = $user && $user->roles()
            ->whereIn('slug', ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'])
            ->exists();

        if (! $isAdmin) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Accès refusé. Réservé aux administrateurs.',
                'errors' => (object) [],
                'code' => 'forbidden',
            ], 403);
        }

        return $next($request);
    }
}
