<?php

namespace Tests\Feature\Security;

use App\Enums\AgentStatut;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * SEC-025 — back-office web : la règle « compte actif » de l'API (EnsureAccountIsActive) s'applique
 * à la connexion web et à chaque requête d'une session déjà ouverte.
 */
class WebAccountActiveTest extends TestCase
{
    use CreatesFieldAgents, RefreshDatabase;

    public function test_agent_suspendu_avec_utilisateur_actif_refuse_a_la_connexion_web(): void
    {
        [$user, $agent] = $this->fieldAgent('ROLE_ADMIN');
        $agent->update(['statut' => AgentStatut::SUSPENDU]);

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'TEST_password123'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_agent_actif_se_connecte(): void
    {
        [$user] = $this->fieldAgent('ROLE_ADMIN');

        $this->from('/login')->post('/login', ['email' => $user->email, 'password' => 'TEST_password123'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_session_ouverte_coupee_apres_suspension_de_l_agent(): void
    {
        [$user, $agent] = $this->fieldAgent('ROLE_ADMIN');
        $this->actingAs($user)->get('/profile')->assertOk();

        $agent->update(['statut' => AgentStatut::SUSPENDU]);
        $this->app['auth']->forgetGuards();

        $this->actingAs($user->fresh())->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_session_ouverte_coupee_apres_desactivation_du_compte(): void
    {
        $user = $this->makeUser('ROLE_ADMIN');
        $this->actingAs($user)->get('/profile')->assertOk();

        $user->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->actingAs($user->fresh())->get('/profile')->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
