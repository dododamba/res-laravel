<?php

namespace Tests\Feature\Backend;

use App\Models\Agent;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Personne;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-006 : POST /recensements (route legacy, administrateurs) — l'uuid fourni devient l'id serveur
 * et l'enquêteur est l'agent du jeton.
 */
class CreateRecensementApiTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private function payload(array $extra = []): array
    {
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_Q_BE006', 'code' => 'TEST-Q6']);
        $c = Carre::create(['id' => (string) Str::uuid(), 'quartier_id' => $q->id, 'nom' => 'TEST_C_BE006', 'code' => 'TEST-C6', 'slug' => 'test-c6']);
        $besoin = BesoinPrioritaire::create(['nom' => 'TEST_Besoin', 'code' => 'TEST-B6']);

        return array_merge([
            'chefNom' => 'TEST_Nom', 'chefPrenom' => 'TEST_Prenom', 'chefSexe' => 'M', 'chefAge' => 40,
            'chefTelephone' => '660000001', 'quartier_id' => $q->id, 'carre_id' => $c->id,
            'numeroPorte' => 'TEST-6', 'adresse' => 'TEST_Rue BE006',
            'nombrePersonnes' => 2, 'nombreHommes' => 1, 'nombreFemmes' => 1, 'nombreEnfants' => 0,
            'nombreJeunes' => 0, 'nombreHandicapes' => 0, 'instructionAucun' => 0, 'instructionPrimaire' => 1,
            'instructionSecondaire' => 1, 'instructionSuperieur' => 0, 'priorites' => [$besoin->id],
        ], $extra);
    }

    public function test_uuid_fourni_devient_id_et_enqueteur_est_l_agent_du_jeton(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $fonction = Fonction::create(['nom' => 'TEST_Fct6', 'code' => 'TEST-F6']);
        $personne = Personne::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_N', 'prenom' => 'TEST_P', 'genre' => 'M', 'email' => 'test_be006@test.local']);
        $agent = Agent::create([
            'id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $fonction->id,
            'matricule' => 'TEST-AG-BE006', 'statut' => 'actif', 'user_id' => $admin->id,
        ]);
        $uuid = (string) Str::uuid();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/recensements', $this->payload(['uuid' => $uuid]))
            ->assertStatus(201)
            ->assertJsonPath('data.id', $uuid)
            ->assertJsonPath('data.uuid', $uuid);

        $rec = Recensement::findOrFail($uuid);
        $this->assertSame($agent->id, $rec->enqueteur_id);
    }

    public function test_sans_uuid_un_identifiant_est_genere(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/recensements', $this->payload())->assertStatus(201);

        $id = $r->json('data.id');
        $this->assertTrue(Str::isUuid($id));
        $this->assertSame($id, $r->json('data.uuid'));
        $this->assertNull(Recensement::findOrFail($id)->enqueteur_id, 'administrateur sans fiche agent : aucun enquêteur inventé');
    }
}
