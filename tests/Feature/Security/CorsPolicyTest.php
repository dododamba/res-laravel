<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/**
 * SEC-015 — CORS : sans credentials ; origines explicites (application Capacitor).
 *
 * NB : CORS_ALLOWED_ORIGINS (env) surcharge la liste par défaut de config/cors.php ;
 * .env.example:49 vaut « * » (à corriger par a12). Les tests d'origine appliquent donc
 * explicitement la liste par défaut du fichier de configuration.
 */
class CorsPolicyTest extends TestCase
{
    private const DEFAULT_ORIGINS = [
        'https://localhost', 'http://localhost', 'capacitor://localhost', 'ionic://localhost', 'http://localhost:8100',
    ];

    private function preflight(string $origin)
    {
        return $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type,x-requested-with',
        ]);
    }

    public function test_aucun_credential_cors_avec_la_configuration_reelle(): void
    {
        $this->assertFalse(config('cors.supports_credentials'));
        $this->assertNull($this->preflight('https://localhost')->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_la_liste_par_defaut_du_fichier_est_celle_du_mobile(): void
    {
        $source = file_get_contents(config_path('cors.php'));
        $this->assertStringContainsString(implode(',', self::DEFAULT_ORIGINS), $source);
    }

    public function test_origines_de_l_application_mobile_autorisees(): void
    {
        config(['cors.allowed_origins' => self::DEFAULT_ORIGINS]);

        foreach (['https://localhost', 'capacitor://localhost', 'http://localhost'] as $origin) {
            $this->assertSame($origin, $this->preflight($origin)->headers->get('Access-Control-Allow-Origin'), $origin);
        }
    }

    public function test_origine_tierce_refusee(): void
    {
        config(['cors.allowed_origins' => self::DEFAULT_ORIGINS]);

        $allowed = $this->preflight('https://site-malveillant.example')->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame('https://site-malveillant.example', $allowed);
        $this->assertNotSame('*', $allowed);
    }
}
