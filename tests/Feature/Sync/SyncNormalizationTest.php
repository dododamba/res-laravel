<?php

namespace Tests\Feature\Sync;

use App\Models\Maison;
use App\Models\MembreMenage;
use App\Models\Operateur;
use App\Models\Parameters\BesoinPrioritaire;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Secteur;
use App\Models\Parameters\TypeBatiment;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * BE-001 / BE-022 / DB-005 / DB-014 (DEC-014, DEC-019, DEC-042) — /sync branché sur
 * RecordCompletenessService et HouseholdCompositionService : aucune valeur inventée, membres stockés
 * un par un, référentiels par identifiant exact, fiche incomplète acceptée, fiche invalide refusée.
 */
class SyncNormalizationTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private BesoinPrioritaire $besoin;

    private CategorieOperateur $categorie;

    private Secteur $secteur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();
        // Référentiels « leurres » : l'ancien code s'en servait comme valeur par défaut (first()).
        $this->besoin = BesoinPrioritaire::create(['nom' => 'TEST_Eau', 'code' => 'TEST-EAU']);
        $this->categorie = CategorieOperateur::create(['nom' => 'TEST_Informel', 'code' => 'TEST-INF']);
        $this->secteur = Secteur::create(['nom' => 'TEST_Commerce', 'code' => 'TEST-COM']);
        TypeBatiment::create(['nom' => 'TEST_Villa', 'code' => 'TEST-VILLA']);
    }

    public function test_menage_complet_membres_stockes_et_compteurs_calcules(): void
    {
        $chef = (string) Str::uuid();
        $m = $this->menagePayload([
            'handicap' => 0,
            'priorites' => [$this->besoin->id],
            'hommes' => 9, // ignoré : calculé depuis les membres (DEC-042)
            'members' => [
                ['uuid' => $chef, 'nom' => 'TEST_Chef', 'prenom' => 'TEST_A', 'sexe' => 'M', 'age' => 40, 'lien' => 'Chef', 'profession' => 'TEST_Prof', 'niveauScolaire' => 'Primaire'],
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Epouse', 'prenom' => 'TEST_B', 'sexe' => 'F', 'age' => 30, 'lien' => 'Conjoint'],
                ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Enfant', 'prenom' => 'TEST_C', 'sexe' => 'F', 'age' => 5, 'lien' => 'Enfant'],
            ],
        ]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);
        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertSame([], $r['missing_fields']);

        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertSame(3, MembreMenage::where('recensement_id', $rec->id)->count());
        $this->assertSame('TEST_Chef', MembreMenage::find($chef)->nom);
        $this->assertSame(3, $rec->nombre_personnes);
        $this->assertSame(1, $rec->nombre_hommes);
        $this->assertSame(2, $rec->nombre_femmes);
        $this->assertSame(1, $rec->nombre_enfants);
        $this->assertSame('TEST_Chef', $rec->chef_nom);
        $this->assertFalse($rec->est_incomplet);
        $this->assertSame([$this->besoin->id], $rec->priorites->pluck('id')->all());
    }

    public function test_menage_minimal_incomplet_aucune_valeur_inventee(): void
    {
        $m = ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id, 'carreId' => $this->c->id];

        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);
        $this->assertSame('incomplete', $r['status']);
        $this->assertNull($r['reason']);
        // FORM-001 : seuls les champs obligatoires sont signalés (téléphone, besoins et handicap sont facultatifs).
        $this->assertEqualsCanonicalizing(['members', 'chef', 'adresse'], $r['missing_fields']);

        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);
        $this->assertTrue($rec->est_incomplet);
        $this->assertNull($rec->chef_nom);           // plus de « Inconnu »
        $this->assertNull($rec->chef_age);           // plus d'âge 35
        $this->assertNull($rec->chef_telephone);     // plus de 0600000000
        $this->assertNull($rec->adresse);            // plus de « Adresse Terrain »
        $this->assertNull($rec->nombre_hommes);      // plus de H = F = 1
        $this->assertNull($rec->nombre_femmes);
        $this->assertNull($rec->numero_porte);
        $this->assertSame(0, $rec->priorites()->count()); // plus de BesoinPrioritaire::first()
        $this->assertNotNull($rec->nom_recensement);
        $this->assertSame((string) $this->c->id, (string) $rec->carre_id);
    }

    public function test_deux_menages_sans_telephone_ne_sont_plus_des_doublons(): void
    {
        // Avant : 0600000000 + « Adresse Terrain » inventés → le 2e ménage était rejeté comme doublon.
        $a = ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id, 'carreId' => $this->c->id];
        $b = ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id, 'carreId' => $this->c->id];

        $res = $this->syncPush($this->agentUser, ['menages' => [$a, $b]])->assertOk();
        $this->assertSame(2, $res->json('data.summary.incomplete'));
    }

    public function test_menage_invalide_refuse_sans_ecriture(): void
    {
        $deuxChefs = $this->menagePayload(['members' => [
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_1', 'lien' => 'Chef'],
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_2', 'lien' => 'Chef'],
        ]]);
        $besoinLibelle = $this->menagePayload(['priorites' => ['Eau potable']]);
        $membreUuidInvalide = $this->menagePayload(['members' => [['uuid' => 'membre-1', 'nom' => 'TEST_X', 'lien' => 'Chef']]]);

        $res = $this->syncPush($this->agentUser, ['menages' => [$deuxChefs, $besoinLibelle, $membreUuidInvalide]])->assertOk();

        $r = $this->resultFor($res, $deuxChefs['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('members', $r['errors']);

        $r = $this->resultFor($res, $besoinLibelle['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('priorites.0', $r['errors']);

        $r = $this->resultFor($res, $membreUuidInvalide['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('members.0.uuid', $r['errors']);

        $this->assertSame(0, Recensement::withoutGlobalScopes()->count());
        $this->assertSame(0, MembreMenage::count());
    }

    public function test_identifiant_de_membre_d_un_autre_menage_conflit(): void
    {
        $membre = (string) Str::uuid();
        $a = $this->menagePayload(['members' => [['uuid' => $membre, 'nom' => 'TEST_A', 'lien' => 'Chef']]]);
        $this->syncPush($this->agentUser, ['menages' => [$a]])->assertOk();

        $b = $this->menagePayload(['members' => [['uuid' => $membre, 'nom' => 'TEST_B', 'lien' => 'Chef']]]);
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$b]]), $b['uuid']);
        $this->assertSame(['conflict', 'uuid_collision'], [$r['status'], $r['reason']]);
        $this->assertNull(Recensement::withoutGlobalScopes()->find($b['uuid']), 'ménage annulé avec ses membres');
        $this->assertSame('TEST_A', MembreMenage::find($membre)->nom);
    }

    public function test_operateur_referentiels_par_id_rien_par_defaut(): void
    {
        $libelle = $this->operateurPayload(['categorie' => 'Informel', 'secteurActivite' => 'Commerce']);
        $minimal = ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id, 'carreId' => $this->c->id];
        $complet = $this->operateurPayload(['categorie' => $this->categorie->id, 'secteurActivite' => $this->secteur->id, 'effectif' => 4, 'raisonSociale' => '']);

        $res = $this->syncPush($this->agentUser, ['operateurs' => [$libelle, $minimal, $complet]])->assertOk();

        $r = $this->resultFor($res, $libelle['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('categorie_id', $r['errors']);
        $this->assertArrayHasKey('secteur_id', $r['errors']);

        $r = $this->resultFor($res, $minimal['uuid']);
        $this->assertSame('incomplete', $r['status']);
        $op = Operateur::withoutGlobalScopes()->find($minimal['uuid']);
        $this->assertNull($op->nom_commercial);   // plus de « Inconnu »
        $this->assertNull($op->categorie_id);     // plus de CategorieOperateur::first()
        $this->assertNull($op->secteur_id);       // plus de Secteur::first()
        $this->assertNull($op->effectif_total);   // plus d'effectif 1

        $r = $this->resultFor($res, $complet['uuid']);
        $this->assertSame('accepted', $r['status'], json_encode($r));
        $op = Operateur::withoutGlobalScopes()->find($complet['uuid']);
        $this->assertSame($this->categorie->id, $op->categorie_id);
        $this->assertSame(4, $op->effectif_total);
        $this->assertNull($op->effectif_hommes);  // plus de « hommes = total »
        $this->assertNull($op->nom_entreprise);   // plus de recopie du nom commercial
        $this->assertSame('TEST_Prenom', $op->promoteur_prenom);
        $this->assertSame('TEST_Nom', $op->promoteur_nom);
    }

    public function test_habitat_libelle_refuse_minimal_incomplet_et_menage_inconnu(): void
    {
        $libelle = $this->habitatPayload(['typeHabitation' => 'Villa']);
        $minimal = ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id, 'carreId' => $this->c->id];
        $menageInconnu = $this->habitatPayload(['recensementId' => (string) Str::uuid()]);

        $res = $this->syncPush($this->agentUser, ['habitats' => [$libelle, $minimal, $menageInconnu]])->assertOk();

        $r = $this->resultFor($res, $libelle['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('type_construction_id', $r['errors']);

        $r = $this->resultFor($res, $minimal['uuid']);
        $this->assertSame('incomplete', $r['status']);
        $m = Maison::withoutGlobalScopes()->find($minimal['uuid']);
        $this->assertNull($m->adresse);
        $this->assertNull($m->nombre_hommes);
        $this->assertTrue($m->est_incomplet);

        $r = $this->resultFor($res, $menageInconnu['uuid']);
        $this->assertSame(['rejected', 'validation'], [$r['status'], $r['reason']]);
        $this->assertArrayHasKey('recensement_id', $r['errors']);
    }
}
