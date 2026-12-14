<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Agent;
use App\Models\Personne;
use App\Models\Maison;
use App\Models\Parameters\Quartier;
use App\Models\Parameters\Carre;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\TypeBatiment;
use App\Models\Parameters\CategorieActivite;
use App\Models\Parameters\TypePropriete;
use App\Models\Parameters\SourceEau;
use App\Models\Parameters\SourceEnergie;
use App\Models\Parameters\Assainissement;
use App\Models\Parameters\GestionDechet;
use App\Enums\AgentStatut;
use App\Enums\MaisonStatut;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class HabitatApiAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $enqueteurUser;
    private Agent $enqueteurAgent;
    private Quartier $quartier;
    private Carre $carre;
    private TypeBatiment $typeBatiment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

        // 1. Géographie
        $this->quartier = Quartier::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Quartier Mairie 3',
            'code' => 'QM3',
            'slug' => 'quartier-mairie-3'
        ]);

        $this->carre = Carre::create([
            'id' => (string) Str::uuid(),
            'quartier_id' => $this->quartier->id,
            'nom' => 'Carré 12',
            'code' => 'CR-12',
            'slug' => 'carre-12'
        ]);

        // 2. Paramètre référentiel
        $this->typeBatiment = TypeBatiment::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Villa / Maison individuelle',
            'code' => 'VILLA',
            'slug' => 'villa-maison-individuelle'
        ]);

        // 3. Admin & Enquêteur
        $this->admin = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'admin@recensement.gov',
            'password' => bcrypt('password123'),
            'firstname' => 'Admin',
            'lastname' => 'User',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $this->admin->roles()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Admin',
            'slug' => 'ROLE_ADMIN',
            'description' => 'Admin'
        ]);

        $this->enqueteurUser = User::create([
            'id' => (string) Str::uuid(),
            'email' => 'enqueteur.habitat@recensement.gov',
            'password' => bcrypt('password123'),
            'firstname' => 'Jean',
            'lastname' => 'Dupont',
            'is_verified' => true,
            'is_active' => true,
        ]);
        $this->enqueteurUser->roles()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Enquêteur',
            'slug' => 'ROLE_ENQUETEUR',
            'description' => 'Field collector'
        ]);

        $fonction = Fonction::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Enquêteur',
            'code' => 'ENQ',
            'slug' => 'enqueteur'
        ]);

        $personne = Personne::create([
            'id' => (string) Str::uuid(),
            'nom' => 'Dupont',
            'prenom' => 'Jean',
            'telephone' => '0699001122',
            'email' => 'enqueteur.habitat@recensement.gov'
        ]);

        $this->enqueteurAgent = Agent::create([
            'id' => (string) Str::uuid(),
            'personne_id' => $personne->id,
            'fonction_id' => $fonction->id,
            'user_id' => $this->enqueteurUser->id,
            'matricule' => 'AGT-2026-HAB',
            'sexe' => 'M',
            'statut' => AgentStatut::ACTIF,
        ]);

        \App\Models\Affectation::create([
            'id' => (string) Str::uuid(),
            'agent_id' => $this->enqueteurAgent->id,
            'fonction_id' => $fonction->id,
            'quartier_id' => $this->quartier->id,
            'carre_id' => $this->carre->id,
            'date_debut' => now()->subDays(5),
            'statut' => 'actif',
        ]);

        $this->admin->refresh();
        $this->enqueteurUser->refresh();
    }

    /**
     * Test 1: Création d'une habitation par l'enquêteur via la route réellement utilisée par le mobile
     * (POST /api/v1/sync, clé `maisons`) avec numéro de porte string, champs étendus et photo base64 — QA-002.
     * La route legacy POST /api/v1/maisons est réservée aux administrateurs (SEC-003/DEC-012) : 403 vérifié.
     */
    public function test_creation_maison_api_avec_numero_porte_string_et_champs_etendus(): void
    {
        // QA-005 (a11, V3 Lot 1-2) : `quartier_id` ajouté au payload — DEC-041 (quartier + carré obligatoires
        // pour une fiche terrain) et DEC-043(2) (habitat : quartier lu dans le payload, pas déduit du carré).
        // Le formulaire mobile l'envoie (habitat.page.ts). Sans lui : rejected/validation (testé plus bas).
        $payload = [
            'uuid' => (string) Str::uuid(),
            'numeroPorte' => 'PORTE-104-B',
            'adresse' => 'Avenue du 15 Août',
            'quartier_id' => $this->quartier->id,
            'carre_id' => $this->carre->id,
            'typeHabitation' => $this->typeBatiment->id,
            'anneeConstruction' => 2015,
            'nombrePieces' => 5,
            'nombreEtages' => 1,
            'materiauMurs' => 'Ciment / Parpaing',
            'materiauToiture' => 'Zinc / Tôle ondulée',
            'gpsLatitude' => -4.325,
            'gpsLongitude' => 15.312,
            'gpsAltitude' => 280,
            'gpsPrecision' => 4,
            'gpsDateCapture' => now()->toIso8601String(),
            'proprietaire_nom' => 'Paul Nguesso',
            'proprietaire_telephone' => '066554433',
            'documents' => [
                [
                    'type' => 'facade',
                    'label' => 'Photo Façade',
                    'preview' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
                ]
            ]
        ];

        // La route legacy est refusée à l'enquêteur et n'écrit rien.
        $this->actingAs($this->enqueteurUser, 'sanctum')
            ->postJson('/api/v1/maisons', $payload)
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
        $this->assertDatabaseMissing('maisons', ['id' => $payload['uuid']]);

        $response = $this->actingAs($this->enqueteurUser, 'sanctum')
                         ->postJson('/api/v1/sync', ['maisons' => [$payload]]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.maisons.0', $payload['uuid']);
        // Contrat §3.6 : résultat par fiche. Champs attendus absents (usage, statut foncier, eau…) → incomplete.
        $response->assertJsonPath('data.results.0.uuid', $payload['uuid']);
        $response->assertJsonPath('data.results.0.type', 'habitat');
        $response->assertJsonPath('data.results.0.status', 'incomplete');
        $response->assertJsonPath('data.results.0.server_status', MaisonStatut::SOUMIS->value);
        $this->assertContains('usage_principal_id', $response->json('data.results.0.missing_fields'));

        $this->assertDatabaseHas('maisons', [
            'id' => $payload['uuid'],
            'numero_porte' => 'PORTE-104-B',
            'adresse' => 'Avenue du 15 Août',
            'annee_construction' => 2015,
            'nombre_pieces' => 5,
            'nombre_etages' => 1,
            'materiau_murs' => 'Ciment / Parpaing',
            'carre_id' => $this->carre->id,
            'statut' => MaisonStatut::SOUMIS->value
        ]);

        $maison = Maison::find($payload['uuid']);
        $this->assertNotNull($maison);
        $this->assertEquals(1, $maison->getMedia('photos_habitation')->count());
        $this->assertEquals($this->enqueteurAgent->id, $maison->enqueteur_id);
        $this->assertEquals($this->typeBatiment->id, $maison->type_construction_id);
        $this->assertTrue((bool) $maison->est_incomplet);

        // Même fiche sans quartier (nouvel uuid) : DEC-041 → rejected/validation, rien d'écrit.
        $sansQuartier = array_merge($payload, ['uuid' => (string) Str::uuid(), 'numeroPorte' => 'PORTE-105']);
        unset($sansQuartier['quartier_id']);
        $res = $this->actingAs($this->enqueteurUser, 'sanctum')->postJson('/api/v1/sync', ['maisons' => [$sansQuartier]]);
        $res->assertOk()->assertJsonPath('data.results.0.status', 'rejected')
            ->assertJsonPath('data.results.0.reason', 'validation')
            ->assertJsonCount(0, 'data.maisons');
        $this->assertArrayHasKey('quartier_id', $res->json('data.results.0.errors'));
        $this->assertDatabaseMissing('maisons', ['id' => $sansQuartier['uuid']]);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('media')->where('model_id', $sansQuartier['uuid'])->count());
    }

    /**
     * Test 1 bis: la route legacy POST /api/v1/maisons reste fonctionnelle pour un administrateur
     * (numéro de porte string, champs étendus, photo) — couverture du contrôleur legacy conservée.
     */
    public function test_creation_maison_route_legacy_par_administrateur(): void
    {
        $payload = [
            'uuid' => (string) Str::uuid(),
            'numeroPorte' => 'PORTE-104-B',
            'adresse' => 'Avenue du 15 Août',
            'carre_id' => $this->carre->id,
            'typeHabitation' => $this->typeBatiment->id,
            'anneeConstruction' => 2015,
            'nombrePieces' => 5,
            'nombreEtages' => 1,
            'materiauMurs' => 'Ciment / Parpaing',
            'materiauToiture' => 'Zinc / Tôle ondulée',
            'gpsLatitude' => -4.325,
            'gpsLongitude' => 15.312,
            'gpsAltitude' => 280,
            'gpsPrecision' => 4,
            'gpsDateCapture' => now()->toIso8601String(),
            'proprietaire_nom' => 'Paul Nguesso',
            'proprietaire_telephone' => '066554433',
            'documents' => [
                [
                    'type' => 'facade',
                    'label' => 'Photo Façade',
                    'preview' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
                ]
            ]
        ];

        $response = $this->actingAs($this->admin, 'sanctum')
                         ->postJson('/api/v1/maisons', $payload);

        $response->assertStatus(201);
        $response->assertJsonPath('success', true);

        $this->assertDatabaseHas('maisons', [
            'id' => $payload['uuid'],
            'numero_porte' => 'PORTE-104-B',
            'adresse' => 'Avenue du 15 Août',
            'annee_construction' => 2015,
            'nombre_pieces' => 5,
            'nombre_etages' => 1,
            'materiau_murs' => 'Ciment / Parpaing',
            'carre_id' => $this->carre->id,
            'statut' => MaisonStatut::SOUMIS->value
        ]);

        $maison = Maison::find($payload['uuid']);
        $this->assertNotNull($maison);
        $this->assertEquals(1, $maison->getMedia('photos_habitation')->count());
    }

    /**
     * Test 2: Synchronisation push en lot — référentiels et médias.
     *
     * QA-005 (a11, V3 Lot 1-2). Ancienne règle : libellés texte (« Villa / Maison individuelle »,
     * « Titre foncier »…) résolus en UUID par LIKE, fiche acceptée. Nouvelle règle : contrat gelé §3.6
     * (« paramètres transmis par id ; aucune résolution par LIKE ni repli first() »), BE-022, DEC-046 :
     * un libellé = id de référentiel inexistant → rejected/validation avec erreur par champ, rien d'écrit
     * (ni fiche, ni photo). La même fiche envoyée avec les ids est acceptée, photo comprise.
     */
    public function test_push_sync_maison_avec_libelles_texte_et_photos(): void
    {
        $usage = CategorieActivite::create(['id' => (string) Str::uuid(), 'nom' => 'Habitation exclusive', 'code' => 'HAB-EXC', 'slug' => 'habitation-exclusive']);
        $statutFoncier = TypePropriete::create(['id' => (string) Str::uuid(), 'nom' => 'Titre foncier', 'code' => 'TF', 'slug' => 'titre-foncier']);

        $habitatId = (string) Str::uuid();
        $fiche = [
            'id' => $habitatId, // alias toléré de `uuid` (DEC-048 (6))
            'numero_porte' => 'REF-99',
            'adresse' => 'Rue des Palmier',
            'quartier_id' => $this->quartier->id,
            'carre_id' => $this->carre->id,
            'typeHabitation' => 'Villa / Maison individuelle', // libellé texte : plus résolu
            'usage' => 'Habitation exclusive',
            'statutFoncier' => 'Titre foncier',
            'anneeConstruction' => 2020,
            'nombrePieces' => 4,
            'gps_latitude' => -4.123,
            'gps_longitude' => 15.456,
            'documents' => [
                [
                    'type' => 'facade',
                    'label' => 'Photo Façade',
                    'preview' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
                ]
            ]
        ];

        $response = $this->actingAs($this->enqueteurUser, 'sanctum')
                         ->postJson('/api/v1/sync', ['habitats' => [$fiche]]);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.results.0.uuid', $habitatId);
        $response->assertJsonPath('data.results.0.status', 'rejected');
        $response->assertJsonPath('data.results.0.reason', 'validation');
        $response->assertJsonCount(0, 'data.maisons');
        $errors = $response->json('data.results.0.errors');
        foreach (['type_construction_id', 'usage_principal_id', 'statut_foncier_id'] as $champ) {
            $this->assertArrayHasKey($champ, $errors, json_encode($errors));
        }
        $this->assertDatabaseMissing('maisons', ['id' => $habitatId]);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('media')->where('model_id', $habitatId)->count());

        // Même fiche avec les ids des référentiels : acceptée, photo attachée.
        $fiche = array_merge($fiche, [
            'typeHabitation' => $this->typeBatiment->id,
            'usage' => $usage->id,
            'statutFoncier' => $statutFoncier->id,
        ]);
        $response = $this->actingAs($this->enqueteurUser, 'sanctum')
                         ->postJson('/api/v1/sync', ['habitats' => [$fiche]]);
        $response->assertOk()->assertJsonPath('data.maisons.0', $habitatId);
        $this->assertContains($response->json('data.results.0.status'), ['accepted', 'incomplete']);

        $this->assertDatabaseHas('maisons', [
            'id' => $habitatId,
            'numero_porte' => 'REF-99',
            'type_construction_id' => $this->typeBatiment->id,
            'usage_principal_id' => $usage->id,
            'statut_foncier_id' => $statutFoncier->id,
            'annee_construction' => 2020,
            'nombre_pieces' => 4
        ]);
        $this->assertEquals(1, Maison::withoutGlobalScopes()->find($habitatId)->getMedia('photos_habitation')->count());
    }

    /**
     * Test 3: Statistiques d'habitation comptabilisées correctement dans StatisticsService.
     */
    public function test_statistiques_comprennent_les_habitations(): void
    {
        Maison::create([
            'id' => (string) Str::uuid(),
            'numero_porte' => '10',
            'adresse' => 'Rue Test',
            'carre_id' => $this->carre->id,
            'statut' => MaisonStatut::VALIDE
        ]);

        $service = app(\App\Services\StatisticsService::class);
        $globalStats = $service->getGlobalStats($this->admin);

        $this->assertGreaterThanOrEqual(1, $globalStats['total_habitats']);

        $quartierStats = $service->getQuartierStats($this->admin);
        $this->assertNotEmpty($quartierStats['items']);
    }
}
