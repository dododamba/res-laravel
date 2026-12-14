<?php

namespace Tests\Feature\Security\Concerns;

use App\Http\Middleware\EnsureWebPasswordIsChanged;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;

/**
 * SEC-028 — détection et simulation du branchement d'EnsureWebPasswordIsChanged sur le back-office.
 *
 * Le branchement réel (alias dans bootstrap/app.php + groupe authentifié de routes/web.php) appartient
 * à a01. Tant qu'il n'est pas fait, les tests a03 l'appliquent eux-mêmes, à la même place que le
 * branchement prévu : juste après `account.active.web` sur chaque route du groupe authentifié.
 */
trait WebPasswordChangeWiring
{
    /** Vrai si le middleware est réellement appliqué à la route web nommée (branchement a01 fait). */
    protected function webPasswordGuardIsWired(string $routeName = 'fiscalite.creances-annuelles.store'): bool
    {
        $route = RouteFacade::getRoutes()->getByName($routeName);
        if (! $route) {
            return false;
        }

        $resolved = $this->app['router']->gatherRouteMiddleware($route);
        $route->computedMiddleware = null;

        foreach ($resolved as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, EnsureWebPasswordIsChanged::class)) {
                return true;
            }
        }

        return false;
    }

    /** Applique le middleware aux routes du groupe web authentifié s'il n'y est pas déjà. */
    protected function wireWebPasswordGuardForTests(): void
    {
        if ($this->webPasswordGuardIsWired()) {
            return;
        }

        /** @var Route $route */
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            $middleware = $route->middleware();
            $position = array_search('account.active.web', $middleware, true);
            if ($position === false) {
                continue;
            }
            // Juste après account.active.web, donc avant les `can:` des sous-groupes (comme le branchement prévu).
            array_splice($middleware, $position + 1, 0, [EnsureWebPasswordIsChanged::class]);
            $action = $route->getAction();
            $action['middleware'] = $middleware;
            $route->setAction($action);
            $route->computedMiddleware = null;
        }
    }
}
