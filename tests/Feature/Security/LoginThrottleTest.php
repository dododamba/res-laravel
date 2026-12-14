<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-010 — rate limiting, message d'échec uniforme, pas de verrouillage par un tiers.
 */
class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSecurityActors;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent = $this->makeUser('ROLE_ENQUETEUR', ['email' => 'test_agent_login@test.local']);
    }

    private function login(string $email, string $password, string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/login', ['username' => $email, 'password' => $password]);
    }

    public function test_compte_inconnu_et_mauvais_mot_de_passe_donnent_la_meme_reponse(): void
    {
        $unknown = $this->login('test_inconnu@test.local', 'x');
        $wrong = $this->login('test_agent_login@test.local', 'x');

        $unknown->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
        $wrong->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
        $this->assertSame($unknown->json('message'), $wrong->json('message'));
        $this->assertStringNotContainsString('tentative', $wrong->json('message'));
    }

    public function test_429_apres_5_echecs_puis_meme_le_bon_mot_de_passe_est_refuse(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('test_agent_login@test.local', 'mauvais')->assertStatus(401);
        }

        $this->login('test_agent_login@test.local', 'mauvais')
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_attempts')
            ->assertHeader('Retry-After');

        $this->login('test_agent_login@test.local', 'TEST_password123')->assertStatus(429);
    }

    public function test_un_tiers_ne_verrouille_pas_le_compte_depuis_une_autre_ip(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->login('test_agent_login@test.local', 'mauvais', '10.6.6.6');
        }

        // L'agent légitime, depuis son appareil, se connecte normalement.
        $this->login('test_agent_login@test.local', 'TEST_password123', '10.0.0.42')
            ->assertOk()->assertJsonPath('status', 'success');

        $fresh = $this->agent->fresh();
        $this->assertFalse((bool) $fresh->is_locked);
    }

    public function test_debit_global_par_ip_sur_le_login(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->login("test_spray{$i}@test.local", 'x', '10.9.9.9');
        }

        $this->login('test_spray_last@test.local', 'x', '10.9.9.9')
            ->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
    }

    public function test_limite_generale_sur_les_routes_authentifiees(): void
    {
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($this->agent)];
        $response = $this->getJson('/api/v1/references', $h);
        $response->assertOk();
        $this->assertSame('120', (string) $response->headers->get('X-RateLimit-Limit'));
    }

    public function test_le_compte_inactif_n_est_revele_qu_avec_le_bon_mot_de_passe(): void
    {
        $this->agent->update(['status' => 'suspended', 'is_active' => false]);

        $this->login('test_agent_login@test.local', 'mauvais')->assertStatus(401)->assertJsonPath('code', 'invalid_credentials');
        $this->login('test_agent_login@test.local', 'TEST_password123')->assertStatus(403)->assertJsonPath('code', 'account_inactive');
    }
}
