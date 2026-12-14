<?php

namespace Tests\Feature\Backend;

use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * BE-032 : Agent::affectationsActives() exige date_debut <= maintenant (une affectation future
 * n'est pas encore active).
 */
class AffectationDateDebutTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Agent $agent;

    private Fonction $fonction;

    private Quartier $quartier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->quartier = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_BE032', 'code' => 'TEST-Q32']);
        $personne = Personne::create([
            'id' => (string) Str::uuid(), 'nom' => 'TEST_Agent', 'prenom' => 'TEST', 'genre' => 'M', 'email' => 'test_be032_p@test.local',
        ]);
        $this->fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Enq', 'code' => 'TEST-ENQ32', 'slug' => 'test-enq32']);
        $this->user = User::create(['name' => 'TEST_be032', 'email' => 'test_be032@test.local', 'password' => bcrypt('TEST_password')]);
        $this->agent = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $this->fonction->id,
            'matricule' => 'TEST-AG-BE032', 'statut' => 'actif', 'user_id' => $this->user->id,
        ]);
    }

    private function affecter(string $dateDebut): Affectation
    {
        return Affectation::create([
            'agent_id' => $this->agent->id, 'fonction_id' => $this->fonction->id,
            'quartier_id' => $this->quartier->id, 'date_debut' => $dateDebut,
        ]);
    }

    public function test_affectation_future_n_est_pas_active(): void
    {
        $this->affecter(now()->addDays(3)->toDateTimeString());

        $this->assertSame(0, $this->agent->affectationsActives()->count());

        // Seul consommateur : le tableau de bord fiscal mobile n'affiche pas d'affectation pas encore commencée.
        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/mobile/tax-dashboard')
            ->assertOk()
            ->assertJsonPath('data.affectation', null);
    }

    public function test_affectation_commencee_est_active(): void
    {
        $this->affecter(now()->subDay()->toDateTimeString());

        $this->assertSame(1, $this->agent->affectationsActives()->count());
        $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/mobile/tax-dashboard')
            ->assertOk()
            ->assertJsonPath('data.affectation.quartier', 'TEST_Q_BE032');
    }
}
