<?php

namespace Tests\Feature\Security;

use App\Models\Maison;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Quartier;
use App\Services\AgentScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-020 — les rôles sont comparés par slug EXACT : un libellé trompeur ne donne aucun droit.
 */
class RoleSlugMatchingTest extends TestCase
{
    use CreatesSecurityActors, RefreshDatabase;

    public function test_libelle_contenant_role_super_admin_ne_passe_pas_gate_before(): void
    {
        $this->role('ROLE_TEST_PIEGE', 'TEST_ pseudo ROLE_SUPER_ADMIN');
        $user = $this->makeUser('ROLE_TEST_PIEGE');

        Gate::define('test-sec020-ability', fn () => false);

        $this->assertFalse(Gate::forUser($user)->allows('test-sec020-ability'));
    }

    public function test_vrai_super_admin_passe_gate_before(): void
    {
        $user = $this->makeUser('ROLE_SUPER_ADMIN');
        Gate::define('test-sec020-ability', fn () => false);

        $this->assertTrue(Gate::forUser($user)->allows('test-sec020-ability'));
    }

    public function test_libelle_administrateur_ne_leve_pas_le_cloisonnement(): void
    {
        $this->role('ROLE_TEST_ADJOINT', 'TEST_ Administrateur adjoint');
        $user = $this->makeUser('ROLE_TEST_ADJOINT');

        $this->assertFalse(app(AgentScopeService::class)->isAdmin($user));
        $this->assertTrue(app(AgentScopeService::class)->isAdmin($this->makeUser('ROLE_ADMIN')));

        // Par HTTP (BE-017 : le scope global est coupé en console) : aucune affectation → aucune fiche.
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_SEC020', 'code' => 'TEST-Q-S20', 'slug' => 'test-q-s20']);
        $c = Carre::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_C_SEC020', 'code' => 'TEST-C-S20', 'slug' => 'test-c-s20', 'quartier_id' => $q->id]);
        Maison::create(['id' => (string) Str::uuid(), 'numero_porte' => 'TEST_1', 'adresse' => 'TEST_Rue', 'carre_id' => $c->id]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/sync/pull', ['last_sync_timestamp' => 0])
            ->assertOk()
            ->assertJsonCount(0, 'data.maisons');
    }

    public function test_libelle_enqueteur_ne_permet_pas_de_creer_une_maison(): void
    {
        $this->role('ROLE_TEST_LECTEUR', 'TEST_ ancien ROLE_ENQUETEUR');
        $user = $this->makeUser('ROLE_TEST_LECTEUR');

        $this->assertFalse(Gate::forUser($user)->allows('create', Maison::class));
        $this->assertTrue(Gate::forUser($this->makeUser('ROLE_ENQUETEUR'))->allows('create', Maison::class));
    }
}
