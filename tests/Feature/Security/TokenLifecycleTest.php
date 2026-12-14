<?php

namespace Tests\Feature\Security;

use App\Enums\AgentStatut;
use App\Models\Agent;
use App\Models\Parameters\Fonction;
use App\Models\Personne;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-009 — logout (révocation), expiration configurable, compte suspendu refusé.
 */
class TokenLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use CreatesSecurityActors;

    public function test_le_login_renvoie_la_date_d_expiration(): void
    {
        $this->makeUser('ROLE_ENQUETEUR', ['email' => 'test_exp@test.local']);

        $response = $this->postJson('/api/v1/auth/login', ['username' => 'test_exp@test.local', 'password' => 'TEST_password123'])
            ->assertOk();

        $this->assertNotNull($response->json('data.expires_at'));
        $this->assertSame(10080, config('sanctum.expiration'));
    }

    public function test_logout_revoque_le_jeton_courant_seulement(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $phone = $this->tokenFor($user);
        $tablet = $this->tokenFor($user);

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$phone}"])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(1, PersonalAccessToken::count());

        $this->resetAuth();
        $this->getJson('/api/v1/auth/profile', ['Authorization' => "Bearer {$phone}"])
            ->assertStatus(401)->assertJsonPath('code', 'unauthenticated');

        $this->resetAuth();
        $this->getJson('/api/v1/auth/profile', ['Authorization' => "Bearer {$tablet}"])->assertOk();
    }

    public function test_un_jeton_expire_est_refuse(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $token = $this->tokenFor($user);

        PersonalAccessToken::query()->update(['created_at' => now()->subMinutes(10081)]);

        $this->getJson('/api/v1/auth/profile', ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    public function test_compte_suspendu_apres_emission_du_jeton_est_refuse_et_le_jeton_revoque(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $token = $this->tokenFor($user);

        $this->getJson('/api/v1/auth/profile', ['Authorization' => "Bearer {$token}"])->assertOk();

        $user->update(['status' => 'suspended', 'is_active' => false]);
        $this->resetAuth();

        $this->getJson('/api/v1/dashboard', ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)->assertJsonPath('code', 'account_inactive');
        $this->assertSame(0, PersonalAccessToken::count());

        $this->resetAuth();
        $this->postJson('/api/v1/sync', ['habitats' => []], ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    }

    public function test_agent_suspendu_est_refuse_meme_si_le_compte_utilisateur_est_actif(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $personne = Personne::create(['id' => (string) Str::uuid(), 'prenom' => 'TEST_P', 'nom' => 'TEST_N', 'email' => 'test_p@test.local']);
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_ENQ', 'code' => 'TEST_ENQ', 'slug' => 'test-enq']);
        Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'user_id' => $user->id, 'fonction_id' => $fonction->id,
            'matricule' => 'TEST_SUSP', 'statut' => AgentStatut::SUSPENDU,
        ]);
        $token = $this->tokenFor($user);

        $this->getJson('/api/v1/references', ['Authorization' => "Bearer {$token}"])
            ->assertStatus(401)->assertJsonPath('code', 'account_inactive');
    }
}
