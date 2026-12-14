<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * DEC-012 / SEC-013 / API-007 — enveloppe d'erreur unique {message, errors, code} pour api/*.
 */
class ApiErrorEnvelopeTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSecurityActors;

    private const ENVELOPE = ['success', 'status', 'message', 'errors', 'code', 'requestId'];

    public function test_401_sans_jeton(): void
    {
        $this->getJson('/api/v1/dashboard')
            ->assertStatus(401)
            ->assertJsonStructure(self::ENVELOPE)
            ->assertJsonPath('code', 'unauthenticated')
            ->assertJsonPath('success', false);
    }

    public function test_422_validation_avec_erreurs_par_champ(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertJsonStructure(self::ENVELOPE)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors(['password']);
    }

    public function test_404_route_inconnue(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $this->getJson('/api/v1/route-inexistante', ['Authorization' => 'Bearer '.$this->tokenFor($user)])
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_500_ne_divulgue_ni_message_interne_ni_sql_quand_debug_est_faux(): void
    {
        config(['app.debug' => false]);
        Route::middleware('api')->get('/api/v1/__test_boom', function () {
            throw new \RuntimeException('SQLSTATE[42S22]: Column not found: secret_column in /var/www/app.php');
        });

        $response = $this->getJson('/api/v1/__test_boom')
            ->assertStatus(500)
            ->assertJsonStructure(self::ENVELOPE)
            ->assertJsonPath('code', 'server_error')
            ->assertJsonMissingPath('debug');

        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('secret_column', $response->getContent());
        $this->assertStringNotContainsString('/var/www', $response->getContent());
    }

    public function test_500_ajoute_le_detail_uniquement_en_debug(): void
    {
        config(['app.debug' => true]);
        Route::middleware('api')->get('/api/v1/__test_boom_debug', function () {
            throw new \RuntimeException('detail interne');
        });

        $this->getJson('/api/v1/__test_boom_debug')
            ->assertStatus(500)
            ->assertJsonPath('message', 'Erreur interne du serveur.')
            ->assertJsonPath('debug.message', 'detail interne');
    }

    public function test_les_pages_web_ne_sont_pas_converties_en_json(): void
    {
        $response = $this->get('/page-web-inexistante');
        $response->assertStatus(404);
        $this->assertStringNotContainsString('"code":"not_found"', $response->getContent());
    }
}
