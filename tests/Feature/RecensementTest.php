<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Recensement;
use App\Models\Taxe;
use App\Enums\RecensementStatut;
use App\Models\Parameters\Quartier;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecensementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test : Un enquêteur authentifié peut soumettre un recensement de ménage valide.
     */
    public function test_un_enqueteur_peut_soumettre_un_recensement_valide(): void
    {
        // 1. Initialisation des données (Arrange)
        $user = User::create([
            'email' => 'enqueteur@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Émile',
            'lastname' => 'Zola',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $role = $user->roles()->create([
            'name' => 'Enquêteur',
            'slug' => 'ROLE_ENQUETEUR',
            'description' => 'Agent de collecte terrain'
        ]);

        $quartier = Quartier::create([
            'nom' => 'Quartier Test',
            'code' => 'QT-TEST',
            'slug' => 'quartier-test'
        ]);

        $carre = Carre::create([
            'quartier_id' => $quartier->id,
            'nom' => 'Carré A1',
            'code' => 'CR-A1',
            'slug' => 'carre-a1'
        ]);

        $fonction = \App\Models\Parameters\Fonction::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'nom' => 'Enquêteur',
            'code' => 'ENQ',
            'slug' => 'enqueteur'
        ]);

        $personne = \App\Models\Personne::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'nom' => 'Zola',
            'prenom' => 'Émile',
            'email' => 'enqueteur@recensement.gov'
        ]);

        $agent = \App\Models\Agent::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $user->id,
            'personne_id' => $personne->id,
            'fonction_id' => $fonction->id,
            'matricule' => 'AGT-REC-01',
            'statut' => \App\Enums\AgentStatut::ACTIF,
        ]);

        \App\Models\Affectation::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'agent_id' => $agent->id,
            'fonction_id' => $fonction->id,
            'quartier_id' => $quartier->id,
            'carre_id' => $carre->id,
            'statut' => 'actif',
            'date_debut' => now()->subDays(1),
        ]);

        $besoin = \App\Models\Parameters\BesoinPrioritaire::create([
            'nom' => 'Accès Eau Potable',
            'code' => 'EAU',
            'slug' => 'eau-potable'
        ]);

        $payload = [
            'chefNom' => 'Zola',
            'chefPrenom' => 'Émile',
            'chefSexe' => 'M',
            'chefAge' => 45,
            'chefTelephone' => '0612345678',
            'quartier_id' => $quartier->id,
            'carre_id' => $carre->id,
            'numeroPorte' => '12B',
            'adresse' => 'Rue des Ecrivains',
            'nombrePersonnes' => 3,
            'nombreHommes' => 1,
            'nombreFemmes' => 2,
            'nombreEnfants' => 1,
            'nombreJeunes' => 1,
            'nombreHandicapes' => 0,
            'instructionAucun' => 0,
            'instructionPrimaire' => 1,
            'instructionSecondaire' => 2,
            'instructionSuperieur' => 0,
            'priorites' => [$besoin->id] // Répond à la règle min:1 validation
        ];

        // 2. La route legacy POST /api/v1/recensements est réservée aux administrateurs
        //    (SEC-003/DEC-012) : l'enquêteur reçoit 403 et rien n'est écrit.
        $this->actingAs($user, 'sanctum')
            ->postJson(route('api.v1.recensements.create'), $payload)
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
        $this->assertDatabaseMissing('recensements', ['chef_nom' => 'Zola']);

        // 3. Soumission via la route réellement utilisée par le mobile : POST /api/v1/sync (QA-002).
        $id = (string) \Illuminate\Support\Str::uuid();
        $syncPayload = ['recensements' => [[
            'uuid' => $id,
            'chefNom' => 'Zola',
            'chefPrenom' => 'Émile',
            'chefSexe' => 'M',
            'chefAge' => 45,
            'telephonePrincipal' => '0612345678',
            'quartierId' => $quartier->id,
            'carreId' => $carre->id,
            'numeroPorte' => '12B',
            'adresse' => 'Rue des Ecrivains',
            'hommes' => 1,
            'femmes' => 2,
            'enfants' => 1,
            'jeunes' => 1,
            'handicap' => 0,
            'chefInstruction' => 'Secondaire',
            'priorites' => [$besoin->id],
        ]]];

        $response = $this->actingAs($user, 'sanctum')
                         ->postJson(route('api.v1.sync'), $syncPayload);

        // 4. Assertions sur la réponse JSON et la persistance en base de données (Assert)
        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.recensements.0', $id);

        $this->assertDatabaseHas('recensements', [
            'id' => $id,
            'chef_nom' => 'Zola',
            'nombre_personnes' => 3,
            'enqueteur_id' => $agent->id,
            'statut' => RecensementStatut::SOUMIS->value,
        ]);
        $this->assertDatabaseHas('recensement_besoin_prioritaire', ['recensement_id' => $id, 'besoin_id' => $besoin->id]);
    }

    /**
     * Test : Un recensement incohérent démographiquement est rejeté par la validation.
     */
    public function test_un_recensement_dont_le_total_ne_correspond_pas_a_la_somme_hommes_et_femmes_est_rejete(): void
    {
        // 1. Initialisation
        $user = User::create([
            'email' => 'enqueteur2@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Albert',
            'lastname' => 'Camus',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $user->roles()->create([
            'name' => 'Enquêteur',
            'slug' => 'ROLE_ENQUETEUR',
        ]);

        $payload = [
            'nombrePersonnes' => 10, // Incohérent : total 10 alors que Hommes(2) + Femmes(3) = 5
            'nombreHommes' => 2,
            'nombreFemmes' => 3,
            'nombreEnfants' => 0,
            'nombreJeunes' => 0,
            'nombreHandicapes' => 0,
            'instructionAucun' => 0,
            'instructionPrimaire' => 0,
            'instructionSecondaire' => 0,
            'instructionSuperieur' => 0,
        ];

        // 2. L'enquêteur n'atteint plus la route legacy (SEC-003) : 403 avant toute validation.
        $this->actingAs($user, 'sanctum')
            ->postJson(route('api.v1.recensements.create'), $payload)
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');

        // 3. La règle « total = hommes + femmes » de SaveRecensementRequest (utilisée par la route
        //    legacy et par le back-office web) reste bloquante : vérifiée avec un administrateur (QA-002).
        $admin = User::create([
            'email' => 'admin.rec@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Ada',
            'lastname' => 'Admin',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $admin->roles()->create(['name' => 'Administrateur', 'slug' => 'ROLE_ADMIN']);

        $response = $this->actingAs($admin, 'sanctum')
                         ->postJson(route('api.v1.recensements.create'), $payload);

        // 4. Doit être bloqué par la validation (422 Unprocessable Entity)
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['nombrePersonnes']);
        $this->assertDatabaseCount('recensements', 0);
    }

    /**
     * Test : via POST /api/v1/sync (route du mobile), le total transmis n'est pas pris tel quel :
     * le serveur impose nombre_personnes = hommes + femmes (SyncApiController::push). Un total
     * incohérent n'est donc pas rejeté mais corrigé — comportement actuel documenté (QA-002).
     */
    public function test_sync_impose_total_egal_hommes_plus_femmes(): void
    {
        $user = User::create([
            'email' => 'enqueteur3@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Aimé',
            'lastname' => 'Césaire',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $user->roles()->create(['name' => 'Enquêteur', 'slug' => 'ROLE_ENQUETEUR']);

        $quartier = Quartier::create(['nom' => 'Quartier Sync', 'code' => 'QT-SYNC', 'slug' => 'quartier-sync']);
        $carre = Carre::create(['quartier_id' => $quartier->id, 'nom' => 'Carré S', 'code' => 'CR-S', 'slug' => 'carre-s']);

        $id = (string) \Illuminate\Support\Str::uuid();
        $response = $this->actingAs($user, 'sanctum')->postJson(route('api.v1.sync'), ['recensements' => [[
            'uuid' => $id,
            'chefNom' => 'Cesaire',
            'telephonePrincipal' => '0611110000',
            'adresse' => 'Rue Sync',
            'quartierId' => $quartier->id,
            'carreId' => $carre->id,
            'nombrePersonnes' => 10, // incohérent : 2 + 3 = 5
            'nombreHommes' => 2,
            'nombreFemmes' => 3,
        ]]]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('recensements', [
            'id' => $id,
            'nombre_hommes' => 2,
            'nombre_femmes' => 3,
            'nombre_personnes' => 5,
        ]);
    }

    public function test_un_operateur_cree_recoit_automatiquement_des_taxes_affectees(): void
    {
        $user = User::create([
            'email' => 'operator@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Amina',
            'lastname' => 'Djim',
            'is_verified' => true,
            'is_active' => true,
        ]);

        $user->roles()->create([
            'name' => 'Enquêteur',
            'slug' => 'ROLE_ENQUETEUR',
        ]);

        $categorie = CategorieOperateur::create([
            'nom' => 'Commerce de détail',
            'code' => 'COMMERCE_DETAIL',
            'description' => 'Boutiques et épiceries',
            'is_active' => true,
        ]);

        Taxe::create([
            'code' => 'PAT-COMM',
            'nom' => 'Patente Commerciale et Industrielle',
            'description' => 'Taxe de base',
            'categorie' => 'Patente Commerciale',
            'montant' => 50000,
            'actif' => true,
            'ordre' => 1,
        ]);

        $payload = [
            'nomEntreprise' => 'Boutique Demo',
            'nomCommercial' => 'Boutique Demo',
            'categorie_id' => $categorie->id,
            'telephone' => '77000001',
            'adresse' => 'Avenue de la Paix',
            'quartier_id' => null,
            'carre_id' => null,
            'rccm' => 'RC-001',
            'nif' => 'NIF-001',
        ];

        // 1. Route legacy POST /api/v1/operateurs : réservée aux administrateurs (SEC-003).
        $this->actingAs($user, 'sanctum')
            ->postJson(route('api.v1.operateurs.create'), $payload)
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
        $this->assertDatabaseMissing('operateurs', ['rccm' => 'RC-001']);

        // 2. L'affectation automatique à la création reste portée par la route legacy : vérifiée en admin.
        $admin = User::create([
            'email' => 'admin.op@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Ada',
            'lastname' => 'Admin',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $admin->roles()->create(['name' => 'Administrateur', 'slug' => 'ROLE_ADMIN']);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson(route('api.v1.operateurs.create'), $payload);

        $this->assertEquals(201, $response->status(), 'Erreur lors de la création : ' . json_encode($response->json()));

        $operateur = \App\Models\Operateur::where('rccm', 'RC-001')->firstOrFail();
        $this->assertGreaterThan(0, $operateur->taxesAffectees()->count());
        $this->assertDatabaseHas('taxe_operateurs', [
            'operateur_id' => $operateur->id,
            'taxe_id' => Taxe::where('code', 'PAT-COMM')->first()->id,
        ]);
    }

    /**
     * Test : parcours mobile réel (QA-002). Un opérateur poussé par POST /api/v1/sync n'a pas de taxe
     * à la création (SyncApiController n'appelle pas TaxAssignmentService) ; l'affectation automatique
     * a lieu à la première consultation GET /api/v1/operators/{id}/taxes par un agent du périmètre.
     */
    public function test_operateur_synchronise_recoit_ses_taxes_a_la_premiere_consultation_mobile(): void
    {
        $user = User::create([
            'email' => 'operator.sync@recensement.gov',
            'password' => 'password123',
            'firstname' => 'Amina',
            'lastname' => 'Sync',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $user->roles()->create(['name' => 'Enquêteur', 'slug' => 'ROLE_ENQUETEUR']);

        $quartier = Quartier::create(['nom' => 'Quartier Fiscal', 'code' => 'QT-FISC', 'slug' => 'quartier-fiscal']);
        $carre = Carre::create(['quartier_id' => $quartier->id, 'nom' => 'Carré F', 'code' => 'CR-F', 'slug' => 'carre-f']);
        $fonction = \App\Models\Parameters\Fonction::create([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'nom' => 'Enquêteur', 'code' => 'ENQ', 'slug' => 'enqueteur-fisc',
        ]);
        $personne = \App\Models\Personne::create([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'nom' => 'Sync', 'prenom' => 'Amina', 'email' => 'operator.sync@recensement.gov',
        ]);
        $agent = \App\Models\Agent::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $user->id,
            'personne_id' => $personne->id,
            'fonction_id' => $fonction->id,
            'matricule' => 'AGT-FISC-01',
            'statut' => \App\Enums\AgentStatut::ACTIF,
        ]);
        \App\Models\Affectation::create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'agent_id' => $agent->id,
            'fonction_id' => $fonction->id,
            'quartier_id' => $quartier->id,
            'carre_id' => $carre->id,
            'statut' => \App\Models\Affectation::STATUT_ACTIF,
            'date_debut' => now()->subDay(),
        ]);

        CategorieOperateur::create([
            'nom' => 'Commerce de détail',
            'code' => 'COMMERCE_DETAIL',
            'is_active' => true,
        ]);
        $patente = Taxe::create([
            'code' => 'PAT-COMM',
            'nom' => 'Patente Commerciale et Industrielle',
            'categorie' => 'Patente Commerciale',
            'montant' => 50000,
            'actif' => true,
            'ordre' => 1,
        ]);

        $opId = (string) \Illuminate\Support\Str::uuid();
        $this->actingAs($user, 'sanctum')->postJson(route('api.v1.sync'), ['operateurs' => [[
            'uuid' => $opId,
            'nomCommercial' => 'Boutique Sync',
            'raisonSociale' => 'Boutique Sync SARL',
            'promoteur' => 'Amina Sync',
            'categorie' => 'Commerce',
            'telephone' => '77000002',
            'adresse' => 'Avenue Sync',
            'rccm' => 'RC-SYNC-1',
            'quartierId' => $quartier->id,
            'carreId' => $carre->id,
        ]]])->assertStatus(200)->assertJsonPath('data.operateurs.0', $opId);

        $this->assertDatabaseHas('operateurs', ['id' => $opId, 'enqueteur_id' => $agent->id]);
        $this->assertDatabaseCount('taxe_operateurs', 0);

        $this->actingAs($user, 'sanctum')
            ->getJson(route('api.v1.mobile.operators.taxes', ['id' => $opId]))
            ->assertStatus(200);

        $this->assertDatabaseHas('taxe_operateurs', [
            'operateur_id' => $opId,
            'taxe_id' => $patente->id,
        ]);
    }
}
