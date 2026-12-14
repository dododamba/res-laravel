<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // SEC-015 (a03, V3) : liste explicite au lieu de « * ». Défaut = origines de l'application
    // Capacitor (Android androidScheme https -> https://localhost ; iOS capacitor://localhost ;
    // ionic serve -> http://localhost:8100). Ajouter le domaine du back-office via
    // CORS_ALLOWED_ORIGINS (liste séparée par des virgules) si un navigateur doit appeler l'API.
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', env(
        'CORS_ALLOWED_ORIGINS',
        'https://localhost,http://localhost,capacitor://localhost,ionic://localhost,http://localhost:8100'
    ))))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // SEC-015 : l'API s'authentifie par jeton Bearer, jamais par cookie -> pas de credentials CORS.
    'supports_credentials' => false,

];
