<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

/*
| Configuration Sanctum — SEC-009 (a03, V3).
| Reprise de vendor/laravel/sanctum/config/sanctum.php ; seule `expiration` change
| (null = jetons éternels avant V3).
*/

return [

    'stateful' => explode(',', env('SANCTUM_STATEFUL_DOMAINS', sprintf(
        '%s%s',
        'localhost,localhost:3000,127.0.0.1,127.0.0.1:8000,::1',
        Sanctum::currentApplicationUrlWithPort(),
    ))),

    'guard' => ['web'],

    /*
    | Durée de vie d'un jeton d'API en MINUTES, comptée depuis sa création.
    | Défaut : 10080 (7 jours) — compromis entre usage terrain (réseau instable, connexion
    | hebdomadaire acceptable) et risque d'appareil perdu. Surchargeable par SANCTUM_EXPIRATION
    | (à documenter dans .env.example par a12). Les jetons expirés sont refusés (401) ;
    | purge : `php artisan sanctum:prune-expired --hours=24` (planification : a12).
    | Valeur 0 = pas d'expiration (déconseillé en production).
    */
    'expiration' => ((int) env('SANCTUM_EXPIRATION', 10080)) ?: null,

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
