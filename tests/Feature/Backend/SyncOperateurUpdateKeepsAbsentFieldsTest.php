<?php

namespace Tests\Feature\Backend;

use App\Models\Operateur;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Secteur;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * BE-043 : mise à jour d'un opérateur EXISTANT par POST /sync avec la même uuid (MOB-034 : le mobile réutilise
 * l'uuid de l'opérateur et ne renvoie que ce qu'il connaît).
 *
 * Règle corrigée : un champ ABSENT du corps conserve la valeur du serveur (il ne la remplace plus par NULL),
 * et un champ attendu absent mais connu du serveur ne rend pas la fiche « incomplète ».
 * Constat laissé tel quel (décision en attente) : un champ transmis VIDE ou NULL efface la valeur du serveur.
 */
class SyncOperateurUpdateKeepsAbsentFieldsTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private CategorieOperateur $categorie;

    private Secteur $secteur;

    private string $uuid;

    /** Valeurs connues du serveur que le formulaire mobile n'envoie jamais (clés absentes de son corps). */
    private const JAMAIS_ENVOYES = [
        'effectif_hommes' => 3,
        'effectif_femmes' => 2,
        'effectif_permanents' => 4,
        'effectif_temporaires' => 1,
        'telephone_secondaire' => '0611111111',
        'numero_porte' => 'TEST_P12',
        'promoteur_sexe' => 'F',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));
        $this->setUpSyncFixtures();
        $this->categorie = CategorieOperateur::create(['nom' => 'TEST_Informel', 'code' => 'TEST-INF']);
        $this->secteur = Secteur::create(['nom' => 'TEST_Commerce', 'code' => 'TEST-COM']);

        // Opérateur créé par le terrain, fiche complète avec GPS.
        $creation = $this->corpsMobile([
            'email' => 'test_op@test.local', 'rccm' => 'TEST_RCCM_1', 'nif' => 'TEST_NIF_1',
            'raisonSociale' => 'TEST_Raison', 'statutLocal' => 'Locataire', 'situationFiscale' => 'A jour',
            'dateCreation' => '2020-03-01',
            'gps_latitude' => '12.110000', 'gps_longitude' => '15.050000', 'gps_precision' => 8,
        ]);
        $this->uuid = $creation['uuid'];
        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$creation]])->assertOk(), $this->uuid);
        $this->assertSame('accepted', $r['status'], json_encode($r));

        // Complété ensuite côté serveur (back-office) : données que le mobile ne connaît pas.
        Operateur::withoutGlobalScopes()->whereKey($this->uuid)->update(self::JAMAIS_ENVOYES + ['gps_date_capture' => '2026-11-01 09:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Champs obligatoires du formulaire mobile opérateur (fiscal.page.ts). */
    private function corpsMobile(array $extra = []): array
    {
        return $this->operateurPayload(array_merge([
            'uuid' => $this->uuid ?? (string) Str::uuid(),
            'nomCommercial' => 'TEST_Op_BE043',
            'categorie_id' => $this->categorie->id,
            'secteur_id' => $this->secteur->id,
            'effectif' => 5,
        ], $extra));
    }

    private function operateur(): Operateur
    {
        return Operateur::withoutGlobalScopes()->findOrFail($this->uuid);
    }

    public function test_champs_absents_du_corps_conserves_a_la_mise_a_jour(): void
    {
        // Le mobile ne renvoie que les champs obligatoires, avec un nom et un effectif corrigés.
        $maj = $this->corpsMobile(['nomCommercial' => 'TEST_Op_BE043_modifie', 'effectif' => 12]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$maj]])->assertOk(), $this->uuid);
        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertSame([], $r['missing_fields']);

        $op = $this->operateur();
        // Ce qui est envoyé est bien mis à jour.
        $this->assertSame('TEST_Op_BE043_modifie', $op->nom_commercial);
        $this->assertSame(12, $op->effectif_total);
        $this->assertSame('petite', strtolower((string) ($op->taille?->value ?? $op->taille)), 'taille recalculée depuis l\'effectif transmis');
        $this->assertSame(2, (int) $op->version);

        // Ce qui est absent du corps est conservé.
        foreach (self::JAMAIS_ENVOYES as $champ => $valeur) {
            $this->assertSame($valeur, $op->{$champ}, "$champ conservé");
        }
        $this->assertSame('2026-11-01 09:00:00', $op->gps_date_capture?->format('Y-m-d H:i:s'));
        $this->assertEqualsWithDelta(12.11, $op->gps_latitude, 0.0001, 'GPS conservé');
        $this->assertEqualsWithDelta(15.05, $op->gps_longitude, 0.0001);
        $this->assertEqualsWithDelta(8.0, $op->gps_precision, 0.0001);
        $this->assertSame('test_op@test.local', $op->email);
        $this->assertSame('TEST_RCCM_1', $op->rccm);
        $this->assertSame('TEST_NIF_1', $op->nif);
        $this->assertSame('TEST_Raison', $op->nom_entreprise);
        $this->assertSame('Locataire', $op->statut_local);
        $this->assertSame('A jour', $op->situation_fiscale);
        $this->assertSame('2020-03-01', $op->date_creation_activite?->toDateString());
    }

    public function test_champ_attendu_absent_mais_connu_du_serveur_fiche_pas_incomplete(): void
    {
        $maj = $this->corpsMobile(['nomCommercial' => 'TEST_Op_BE043_modifie']);
        $adresse = $this->operateur()->adresse;
        $promoteur = [$this->operateur()->promoteur_prenom, $this->operateur()->promoteur_nom];
        unset($maj['adresse'], $maj['telephone'], $maj['promoteur'], $maj['effectif']);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$maj]])->assertOk(), $this->uuid);

        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertSame([], $r['missing_fields']);
        $op = $this->operateur();
        $this->assertSame($adresse, $op->adresse);
        $this->assertSame($promoteur, [$op->promoteur_prenom, $op->promoteur_nom]);
        $this->assertSame(5, $op->effectif_total);
        $this->assertNotNull($op->taille, 'taille conservée avec l\'effectif');
        $this->assertFalse((bool) $op->est_incomplet);
        $this->assertNull($op->champs_manquants);
    }

    public function test_creation_inchangee_champ_absent_null_et_fiche_incomplete(): void
    {
        $nouveau = ['uuid' => (string) Str::uuid(), 'quartierId' => $this->q->id, 'carreId' => $this->c->id, 'nomCommercial' => 'TEST_Op_BE043_nouveau'];

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$nouveau]])->assertOk(), $nouveau['uuid']);

        $this->assertSame('incomplete', $r['status'], json_encode($r));
        $op = Operateur::withoutGlobalScopes()->findOrFail($nouveau['uuid']);
        $this->assertNull($op->effectif_total);
        $this->assertNull($op->gps_latitude);
        $this->assertNull($op->telephone);
        $this->assertNotContains('telephone', $op->champs_manquants, 'FORM-001 : téléphone facultatif');
        $this->assertContains('effectif_total', $op->champs_manquants);
    }

    public function test_rejeu_identique_de_la_mise_a_jour_aucune_ecriture(): void
    {
        $maj = $this->corpsMobile(['nomCommercial' => 'TEST_Op_BE043_modifie']);
        $this->syncPush($this->agentUser, ['operateurs' => [$maj]])->assertOk();
        $version = (int) $this->operateur()->version;

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$maj]])->assertOk(), $this->uuid);

        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertSame($version, (int) $this->operateur()->version);
        $this->assertSame(3, $this->operateur()->effectif_hommes);
    }

    /**
     * CONSTAT (comportement actuel, non modifié — décision en attente) : un champ transmis VIDE ou NULL efface
     * la valeur du serveur. C'est le cas réel du formulaire mobile, qui envoie toujours `gps_latitude: ''`,
     * `gps_longitude: ''`, `gps_precision: ''` (GPS non recapturé), `email: ''`, `rccm: ''`, `nif: ''`…
     */
    public function test_constat_champ_transmis_vide_ou_null_efface_la_valeur_du_serveur(): void
    {
        $maj = $this->corpsMobile([
            'gps_latitude' => '', 'gps_longitude' => '', 'gps_precision' => '',
            'email' => '', 'rccm' => null, 'effectif_hommes' => null, 'numero_porte' => '',
        ]);

        $r = $this->resultFor($this->syncPush($this->agentUser, ['operateurs' => [$maj]])->assertOk(), $this->uuid);
        $this->assertSame('accepted', $r['status'], json_encode($r));

        $op = $this->operateur();
        $this->assertNull($op->gps_latitude, 'GPS effacé par une chaîne vide');
        $this->assertNull($op->gps_longitude);
        $this->assertNull($op->gps_precision);
        $this->assertNull($op->email);
        $this->assertNull($op->rccm, 'effacé par null');
        $this->assertNull($op->effectif_hommes);
        $this->assertNull($op->numero_porte);
        // Les champs absents du même corps, eux, sont conservés.
        $this->assertSame('TEST_NIF_1', $op->nif);
        $this->assertSame(2, $op->effectif_femmes);
    }
}
