<?php

require __DIR__ . '/mb-polyfill.php';

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Resources\ApiError;
use Illuminate\Http\Request;
use App\Policies\UserAdministrationPolicy;
use Illuminate\Support\Facades\Gate;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(\App\Http\Middleware\ForceJsonResponse::class);

        $middleware->alias([
            'admin.api' => \App\Http\Middleware\AdminApiMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Enveloppe d'erreur unique de l'API (DEC-012, SEC-013, API-007) — a03.
        // Pour api/* : JSON systématique, jamais de message d'exception interne ni de SQL
        // (sauf clé `debug` quand APP_DEBUG=true). Le back-office web garde le rendu Laravel.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiError::fromThrowable($e, $request);
        });

        // Corrélation journal <-> réponse : le requestId renvoyé au client figure dans le log.
        $exceptions->context(fn () => app()->runningInConsole() && ! app()->runningUnitTests()
            ? []
            : ['request_id' => ApiError::requestId(request())]);
    })
    ->booted(function () {
        // SEC-011 — garde hiérarchique de l'administration des comptes (a03).
        Gate::define('admin.manage-user', [UserAdministrationPolicy::class, 'manageUser']);
        Gate::define('admin.assign-roles', [UserAdministrationPolicy::class, 'assignRoles']);
        Gate::define('admin.manage-permissions', [UserAdministrationPolicy::class, 'managePermissions']);
        Gate::define('admin.assign-fonction', [UserAdministrationPolicy::class, 'assignFonction']);
    })
    ->create();
