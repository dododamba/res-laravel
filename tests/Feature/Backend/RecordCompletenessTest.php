<?php

namespace Tests\Feature\Backend;

use App\Enums\CampagneStatut;
use App\Models\Affectation;
use App\Models\Agent;
use App\Models\Campagne;
use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\Carre;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Fonction;
use App\Models\Parameters\Quartier;
use App\Models\Parameters\Secteur;
use App\Models\Parameters\TypeBatiment;
use App\Models\Personne;
use App\Services\Census\RecordCompletenessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-001 / DEC-019 : une donnée terrain manquante reste NULL, la fiche est marquée incomplète
 * (`est_incomplet`, `champs_manquants`) ; plus aucune valeur inventée ni rattachement par défaut.
 * BE-022 (volet SurveyApi) : référentiels par identifiant exact uniquement.
 */
class RecordCompletenessTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private RecordCompletenessService $service;

    private Carre $carreLeurre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(RecordCompletenessService::class);

        // Référentiels présents en base : l'ancien code les aurait pris par défaut via first().
        $q = Quartier::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_QLeurre', 'code' => 'TEST-QL']);
        $this->carreLeurre = Carre::create(['id' => (string) Str::uuid(), 'quartier_id' => $q->id, 'nom' => 'TEST_CLeurre', 'code' => 'TEST-CL', 'slug' => 'test-cl']);
        CategorieOperateur::create(['nom' => 'TEST_Informel', 'code' => 'TEST-INF']);
        Secteur::create(['nom' => 'TEST_Commerce de détail', 'code' => 'TEST-COM']);
        BesoinPrioritaire::create(['nom' => 'TEST_Eau', 'code' => 'TEST-EAU']);
        TypeBatiment::create(['nom' => 'TEST_Villa', 'code' => 'TEST-VILLA']);
    }

    // ---------------------------------------------------------------- ménage (service)

    public function test_menage_vide_aucune_valeur_inventee(): void
    {
        $r = $this->service->normalizeRecensement(['uuid' => (string) Str::uuid()]);

        $this->assertTrue($r->isValid());
        $this->assertTrue($r->isIncomplete());
        foreach (['chef_nom', 'chef_prenom', 'chef_sexe', 'chef_age', 'chef_telephone', 'adresse', 'numero_porte',
            'quartier_id', 'carre_id', 'nombre_hommes', 'nombre_femmes', 'nombre_personnes', 'instruction_aucun', 'observations'] as $col) {
            $this->assertNull($r->attributes[$col], $col);
        }
        $this->assertSame([], $r->priorites);
        $this->assertSame([], $r->members);
        $this->assertTrue($r->attributes['est_incomplet']);
        // FORM-001 : champs obligatoires seulement ; les facultatifs restent NULL sans être signalés.
        $this->assertEqualsCanonicalizing(['members', 'chef', 'quartier_id'], $r->attributes['champs_manquants']);
    }

    public function test_menage_ancien_format_chef_devient_membre_et_compteurs_calcules(): void
    {
        $uuid = (string) Str::uuid();
        $payload = [
            'uuid' => $uuid, 'quartier_id' => 'q', 'carre_id' => 'c', 'adresse' => 'TEST_Rue 1',
            'chefNom' => 'TEST_Nom', 'chefPrenom' => 'TEST_Prenom', 'chefSexe' => 'F', 'chefAge' => 30,
            'telephonePrincipal' => '66000000', 'telephoneSecondaire' => '99000000', 'chefProfession' => 'TEST_Commerçante',
            'chefInstruction' => 'Supérieur', 'situationMatrimoniale' => 'Mariée', 'handicap' => 0,
            'hommes' => 9, 'femmes' => 9, // compteurs envoyés : ignorés, recalculés (DEC-042)
            'members' => [['nom' => 'TEST_Enfant', 'prenom' => 'TEST_E', 'sexe' => 'M', 'age' => 4, 'lien' => 'Enfant', 'niveauScolaire' => 'Prescolaire']],
            'priorites' => [BesoinPrioritaire::first()->id],
        ];

        $r = $this->service->normalizeRecensement($payload);
        $again = $this->service->normalizeRecensement($payload);

        $this->assertTrue($r->isValid());
        $this->assertFalse($r->isIncomplete(), implode(',', $r->missingFields));
        $this->assertCount(2, $r->members);
        $chef = $r->members[0];
        $this->assertSame('Chef', $chef['lien']);
        $this->assertSame('TEST_Commerçante', $chef['profession']);
        $this->assertSame('Mariée', $chef['situation_matrimoniale']);
        $this->assertSame($again->members[0]['id'], $chef['id'], 'id de membre stable au rejeu');
        $this->assertTrue(Str::isUuid($r->members[1]['id']));
        $this->assertSame('TEST_Nom', $r->attributes['chef_nom']);
        $this->assertSame(30, $r->attributes['chef_age']);
        $this->assertSame('99000000', $r->attributes['chef_telephone2']);
        $this->assertSame(2, $r->attributes['nombre_personnes']);
        $this->assertSame(1, $r->attributes['nombre_hommes']);
        $this->assertSame(1, $r->attributes['nombre_femmes']);
        $this->assertSame(1, $r->attributes['nombre_enfants']);
        $this->assertSame(1, $r->attributes['nombre_jeunes']);
        $this->assertSame(1, $r->attributes['instruction_superieur']);
        $this->assertSame(1, $r->attributes['instruction_prescolaire'], 'DEC-045 (b)(c) : tous les membres, préscolaire dédié');
        $this->assertNull($r->attributes['observations'], 'plus de concaténation matrimoniale/profession');
        $this->assertFalse($r->attributes['est_incomplet']);
        $this->assertNull($r->attributes['champs_manquants']);
    }

    public function test_menage_membre_incomplet_signale_sans_deviner(): void
    {
        $r = $this->service->normalizeRecensement([
            'uuid' => (string) Str::uuid(),
            'members' => [
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_C', 'prenom' => 'TEST_P', 'sexe' => 'M', 'lien' => 'Chef'],
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_X', 'lien' => 'Enfant'],
            ],
        ]);

        $this->assertTrue($r->isValid());
        $this->assertNull($r->attributes['chef_age']);
        $this->assertNull($r->attributes['nombre_enfants']);
        $this->assertNull($r->attributes['nombre_hommes']);
        $this->assertSame(2, $r->attributes['nombre_personnes']);
        $this->assertEqualsCanonicalizing(['members.1.sexe', 'members.1.prenom', 'quartier_id'], $r->missingFields);
        $this->assertNotContains('chef', $r->missingFields);
    }

    public function test_menage_deux_chefs_ou_besoin_en_libelle_invalides(): void
    {
        $r = $this->service->normalizeRecensement([
            'members' => [['lien' => 'Chef', 'sexe' => 'M'], ['lien' => 'chef ', 'sexe' => 'X']],
            'priorites' => ['Accès eau potable / Assainissement'],
        ]);

        $this->assertFalse($r->isValid());
        $this->assertArrayHasKey('members', $r->errors);
        $this->assertArrayHasKey('members.1.sexe', $r->errors);
        $this->assertArrayHasKey('priorites.0', $r->errors);
    }

    // ---------------------------------------------------------------- opérateur / habitat (service)

    public function test_operateur_libelle_de_categorie_refuse_et_rien_par_defaut(): void
    {
        $r = $this->service->normalizeOperateur(['nomCommercial' => 'TEST_Boutique', 'categorie' => 'Informel', 'secteurActivite' => 'Commerce']);

        $this->assertFalse($r->isValid());
        $this->assertArrayHasKey('categorie_id', $r->errors);
        $this->assertArrayHasKey('secteur_id', $r->errors);
        $this->assertNull($r->attributes['categorie_id']);
        $this->assertNull($r->attributes['secteur_id']);
    }

    public function test_operateur_incomplet_sans_valeur_inventee(): void
    {
        $r = $this->service->normalizeOperateur(['nomCommercial' => 'TEST_Boutique', 'promoteur' => 'TEST_Moussa', 'effectif' => 3]);

        $this->assertTrue($r->isValid());
        $this->assertSame('TEST_Moussa', $r->attributes['promoteur_prenom']);
        $this->assertNull($r->attributes['promoteur_nom']);
        $this->assertNull($r->attributes['nom_entreprise']);
        $this->assertSame(3, $r->attributes['effectif_total']);
        $this->assertNull($r->attributes['effectif_hommes']);
        $this->assertNull($r->attributes['effectif_femmes']);
        $this->assertSame('micro', $r->attributes['taille']->value);
        $this->assertEqualsCanonicalizing(['promoteur_nom', 'quartier_id', 'categorie_id'], $r->missingFields);
    }

    public function test_habitat_compteurs_absents_restent_null(): void
    {
        $r = $this->service->normalizeMaison(['numeroPorte' => '12B', 'typeHabitation' => TypeBatiment::first()->id]);

        $this->assertTrue($r->isValid());
        $this->assertNull($r->attributes['nombre_hommes']);
        $this->assertNull($r->attributes['adresse']);
        $this->assertSame(TypeBatiment::first()->id, $r->attributes['type_construction_id']);
        $this->assertNotContains('adresse', $r->missingFields); // DEC-085 : facultative
        $this->assertContains('usage_principal_id', $r->missingFields);
        $this->assertNotContains('type_construction_id', $r->missingFields);
    }

    // ---------------------------------------------------------------- points d'entrée API (legacy admin)

    public function test_post_operateur_sans_localisation_ni_nom_n_est_pas_rattache_par_defaut(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $uuid = (string) Str::uuid();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/operateurs', ['uuid' => $uuid, 'rccm' => 'TEST-RCCM-BE001'])
            ->assertStatus(201);

        $op = Operateur::findOrFail($uuid);
        $this->assertNull($op->carre_id, 'plus de Carre::first()');
        $this->assertNull($op->quartier_id);
        $this->assertNull($op->nom_entreprise, 'plus de ENT-MOB-…');
        $this->assertNull($op->nom_commercial);
        $this->assertTrue($op->est_incomplet);
        $this->assertContains('quartier_id', $op->champs_manquants);
        $this->assertNotContains('carre_id', $op->champs_manquants, 'FORM-001 : carré facultatif');
        $this->assertContains('nom_commercial', $op->champs_manquants);
    }

    public function test_post_operateur_categorie_en_libelle_422(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/operateurs', ['nomCommercial' => 'TEST_Bar', 'categorie_id' => 'TEST_Inf'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['errors' => ['categorie_id']]);
        $this->assertSame(0, Operateur::where('nom_commercial', 'TEST_Bar')->count());
    }

    public function test_post_maison_sans_compteurs_ni_adresse_stocke_null_et_incomplet(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $uuid = (string) Str::uuid();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/maisons', ['uuid' => $uuid, 'numeroPorte' => 'TEST-7', 'carreId' => $this->carreLeurre->id])
            ->assertStatus(201);

        $maison = Maison::findOrFail($uuid);
        $this->assertNull($maison->adresse);
        $this->assertNull($maison->nombre_hommes);
        $this->assertNull($maison->nombre_femmes);
        $this->assertNull($maison->nombre_enfants);
        $this->assertTrue($maison->est_incomplet);
        $this->assertNotContains('adresse', $maison->champs_manquants); // DEC-085 : facultative
        $this->assertContains('type_construction_id', $maison->champs_manquants);
    }

    public function test_post_maison_type_en_libelle_approche_refuse(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');

        // L'ancien code résolvait « Villa » par LIKE %Villa% vers TEST_Villa.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/maisons', ['numeroPorte' => 'TEST-8', 'typeHabitation' => 'Villa'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['type_construction_id']]);
    }

    public function test_affectation_admin_pas_de_campagne_par_defaut(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $fonction = Fonction::create(['nom' => 'TEST_Fonction', 'code' => 'TEST-FCT']);
        $personne = Personne::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_N', 'prenom' => 'TEST_P', 'genre' => 'M', 'email' => 'test_be001_aff@test.local']);
        $agent = Agent::create(['id' => (string) Str::uuid(), 'personne_id' => $personne->id, 'fonction_id' => $fonction->id, 'matricule' => 'TEST-BE001', 'statut' => 'actif']);
        $close = Campagne::create(['nom' => 'TEST_Campagne close', 'code' => 'TEST-CLOSE', 'statut' => CampagneStatut::CLOTUREE]);

        // Seule une campagne clôturée existe : l'ancien code la rattachait (Campagne::first()).
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/agents/{$agent->id}/affectations", ['quartier_id' => $this->carreLeurre->quartier_id])
            ->assertOk();
        $this->assertNull(Affectation::where('agent_id', $agent->id)->first()->campagne_id);

        // AFF-001 : un agent couvrant tout le quartier ne reçoit pas en plus un de ses carrés ; on révoque d'abord.
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/v1/admin/affectations/'.Affectation::where('agent_id', $agent->id)->sole()->id)->assertOk();

        $ouverte = Campagne::create(['nom' => 'TEST_Campagne ouverte', 'code' => 'TEST-OPEN', 'statut' => CampagneStatut::OUVERTE]);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/agents/{$agent->id}/affectations", ['quartier_id' => $this->carreLeurre->quartier_id, 'carre_id' => $this->carreLeurre->id])
            ->assertOk();
        $this->assertSame($ouverte->id, Affectation::where('agent_id', $agent->id)->whereNotNull('carre_id')->first()->campagne_id);
        $this->assertNotSame($close->id, $ouverte->id);
    }
}
