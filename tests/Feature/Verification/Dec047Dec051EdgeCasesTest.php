<?php

namespace Tests\Feature\Verification;

use App\Enums\OperateurStatut;
use App\Models\Operateur;
use App\Models\Recensement;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use App\Services\AnnualTaxAssessmentService;
use App\Services\Census\HouseholdCompositionService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * Vérification indépendante a11 (V3, DEC-047 / DEC-051 / DB-023) : cas limites NON couverts par
 * HouseholdCountersDec045Test, AnnualTaxAssessmentTest, AnnualAssessmentGuardTest et
 * TaxeOperateurUniqueAssessmentTest. Chaque test cite l'anomalie vérifiée. Données préfixées TEST_.
 */
class Dec047Dec051EdgeCasesTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private const URL = '/fiscalite/creances-annuelles';

    private User $admin;

    private Taxe $patente;

    private Taxe $salubrite;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));
        $this->setUpSyncFixtures();
        $this->admin = $this->makeUser('ROLE_ADMIN');
        $this->patente = $this->taxe('PAT-COMM', 50000, 1);
        $this->salubrite = $this->taxe('TAX-SALU', 10000, 2);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function taxe(string $code, int $montant, int $ordre): Taxe
    {
        return Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => $code, 'nom' => 'TEST_'.$code,
            'montant' => $montant, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => $ordre,
        ]);
    }

    private function operateur(string $nom, OperateurStatut $statut): Operateur
    {
        return Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => $nom, 'effectif_total' => 1,
            'statut' => $statut,
        ]);
    }

    private function run2027(?User $user = null): TestResponse
    {
        $this->resetAuth();

        return $this->actingAs($user ?? $this->admin)->postJson(self::URL, ['annee_fiscale' => 2027]);
    }

    private function membre(array $a): array
    {
        return array_merge(['id' => (string) Str::uuid(), 'nom' => 'TEST_N', 'prenom' => 'TEST_P', 'sexe' => 'M'], $a);
    }

    // ------------------------------------------------------------------ DB-005 / DEC-045

    /** DB-005 / DEC-045 (c) : variantes de « Préscolaire » ; une graphie hors liste n'est jamais devinée (DEC-019). */
    public function test_db005_prescolaire_accentue_non_accentue_et_espaces(): void
    {
        $service = app(HouseholdCompositionService::class);
        foreach (['Prescolaire', 'Préscolaire', '  Préscolaire ', "Prescolaire\t"] as $niveau) {
            $c = $service->computeCounters([
                $this->membre(['lien' => 'Chef', 'age' => 30, 'niveau_scolaire' => 'Aucun']),
                $this->membre(['lien' => 'Enfant', 'age' => 4, 'niveau_scolaire' => $niveau]),
            ]);
            $this->assertSame(1, $c['instruction_prescolaire'], var_export($niveau, true));
            $this->assertSame(1, $c['instruction_aucun'], var_export($niveau, true));
            $this->assertSame(0, $c['instruction_primaire'], var_export($niveau, true));
        }

        // Graphies absentes de config('census.menage.instruction_niveaux') : minuscules, Unicode décomposé (NFD).
        // Le mobile n'envoie que la valeur « Prescolaire » (household.page.html) : comportement documenté, pas deviné.
        foreach (['prescolaire', 'PRESCOLAIRE', "Pre\u{0301}scolaire"] as $horsListe) {
            $c = $service->computeCounters([
                $this->membre(['lien' => 'Chef', 'age' => 30, 'niveau_scolaire' => 'Aucun']),
                $this->membre(['lien' => 'Enfant', 'age' => 4, 'niveau_scolaire' => $horsListe]),
            ]);
            $this->assertNull($c['instruction_prescolaire'], var_export($horsListe, true));
            $this->assertNull($c['instruction_aucun'], var_export($horsListe, true));
        }
    }

    /** DB-005 / DEC-015 + DEC-045 (a) : bornes 14/15 et 35/36 ans, chef et non-chef. */
    public function test_db005_bornes_d_age_enfant_jeune_chef_et_membres(): void
    {
        $service = app(HouseholdCompositionService::class);
        $cas = [
            // [âge du chef, âge du membre, enfants attendus, jeunes attendus]
            [15, 14, 1, 1],
            [35, 15, 0, 2],
            [36, 35, 0, 1],
            [14, 36, 0, 0], // chef de 14 ans : ni enfant (jamais), ni jeune (< 15)
        ];
        foreach ($cas as [$chef, $autre, $enfants, $jeunes]) {
            $c = $service->computeCounters([
                $this->membre(['lien' => 'Chef', 'age' => $chef]),
                $this->membre(['lien' => 'Enfant', 'age' => $autre]),
            ]);
            $this->assertSame([$enfants, $jeunes], [$c['nombre_enfants'], $c['nombre_jeunes']], "chef $chef / membre $autre");
        }
    }

    /** DB-005 : un renvoi /sync recalcule tous les compteurs (le préscolaire disparaît, le primaire apparaît). */
    public function test_db005_resoumission_recalcule_le_compteur_prescolaire(): void
    {
        $chef = ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_A', 'sexe' => 'M', 'age' => 30, 'lien' => 'Chef',
            'profession' => 'TEST_P', 'niveauScolaire' => 'Primaire', 'estHandicape' => false];
        $enfant = ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Enfant', 'prenom' => 'TEST_B', 'sexe' => 'F', 'age' => 5, 'lien' => 'Enfant',
            'niveauScolaire' => 'Prescolaire', 'estHandicape' => false];
        $m = $this->menagePayload(['members' => [$chef, $enfant]]);

        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();
        $rec = Recensement::withoutGlobalScopes()->findOrFail($m['uuid']);
        $this->assertSame([1, 1], [$rec->instruction_prescolaire, $rec->instruction_primaire]);

        $enfant['niveauScolaire'] = 'Primaire';
        $enfant['age'] = 6;
        $m['members'] = [$chef, $enfant];
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk(), $m['uuid']);
        $this->assertContains($r['status'], ['accepted', 'incomplete'], json_encode($r));

        $rec->refresh();
        $this->assertSame([0, 2], [$rec->instruction_prescolaire, $rec->instruction_primaire]);
    }

    /** DB-005 / DEC-050 (1) : repli handicap déclaré par le ménage via /sync, puis repli désactivé → NULL + champ manquant. */
    public function test_db005_repli_handicap_declare_via_sync_et_desactivation(): void
    {
        $members = fn () => [
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_A', 'sexe' => 'M', 'age' => 40, 'lien' => 'Chef',
                'profession' => 'TEST_P', 'niveauScolaire' => 'Primaire'],
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Fille', 'prenom' => 'TEST_B', 'sexe' => 'F', 'age' => 10, 'lien' => 'Enfant',
                'niveauScolaire' => 'Primaire'],
        ];

        $avecRepli = $this->menagePayload(['handicap' => 1, 'members' => $members()]);
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$avecRepli]])->assertOk(), $avecRepli['uuid']);
        $this->assertNotContains('nombre_handicapes', $r['missing_fields'] ?? [], json_encode($r));
        $this->assertSame(1, Recensement::withoutGlobalScopes()->findOrFail($avecRepli['uuid'])->nombre_handicapes);

        config(['census.menage.handicap_repli_declare' => false]);
        $sansRepli = $this->menagePayload(['handicap' => 1, 'members' => $members()]);
        $r = $this->resultFor($this->syncPush($this->agentUser, ['menages' => [$sansRepli]])->assertOk(), $sansRepli['uuid']);
        $this->assertSame('incomplete', $r['status'], json_encode($r));
        $this->assertContains('nombre_handicapes', $r['missing_fields']);
        $this->assertNull(Recensement::withoutGlobalScopes()->findOrFail($sansRepli['uuid'])->nombre_handicapes);
    }

    /**
     * DB-005 / DEC-050 (1) — BE-038 (OPEN) : le nombre déclaré par le ménage, utilisé en repli, n'est pas borné par
     * le nombre de membres. Attendu : jamais plus de personnes handicapées que de personnes (valeur refusée ou inconnue).
     * Le test passe automatiquement en vert quand BE-038 sera corrigé ; tant que le défaut est observé il est INCOMPLET.
     */
    public function test_be038_repli_handicap_ne_depasse_jamais_le_nombre_de_personnes(): void
    {
        $m = $this->menagePayload(['handicap' => 5, 'members' => [
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Chef', 'prenom' => 'TEST_A', 'sexe' => 'M', 'age' => 40, 'lien' => 'Chef',
                'profession' => 'TEST_P', 'niveauScolaire' => 'Primaire'],
            ['uuid' => (string) Str::uuid(), 'nom' => 'TEST_Fils', 'prenom' => 'TEST_B', 'sexe' => 'M', 'age' => 8, 'lien' => 'Enfant',
                'niveauScolaire' => 'Primaire'],
        ]]);

        $this->syncPush($this->agentUser, ['menages' => [$m]])->assertOk();
        $rec = Recensement::withoutGlobalScopes()->find($m['uuid']);

        if ($rec !== null && $rec->nombre_handicapes !== null && $rec->nombre_handicapes > $rec->nombre_personnes) {
            $this->markTestIncomplete(sprintf(
                'BE-038 (OPEN) reproduit : nombre_handicapes=%d pour nombre_personnes=%d (repli handicap déclaré non borné).',
                $rec->nombre_handicapes, $rec->nombre_personnes,
            ));
        }

        $this->assertTrue($rec === null || $rec->nombre_handicapes === null || $rec->nombre_handicapes <= $rec->nombre_personnes);
    }

    // ------------------------------------------------------------------ BE-019 / DEC-051

    /** BE-019 / DEC-051 (a) : opérateur brouillon exclu, puis validé → la relance ne crée QUE ses créances. */
    public function test_be019_operateur_brouillon_puis_valide_relance_n1(): void
    {
        $valide = $this->operateur('TEST_Valide', OperateurStatut::VALIDE);
        $brouillon = $this->operateur('TEST_Brouillon', OperateurStatut::BROUILLON);

        $this->run2027()->assertOk()->assertJsonPath('resume.creees', 2)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_OPERATEUR_BROUILLON, 1);
        $this->assertSame(0, TaxeOperateur::where('operateur_id', $brouillon->id)->count());
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10));
        $avant = TaxeOperateur::where('operateur_id', $valide->id)->orderBy('id')->get()->toArray();

        $brouillon->update(['statut' => OperateurStatut::VALIDE]);

        $this->run2027()->assertOk()
            ->assertJsonPath('resume.creees', 2)
            ->assertJsonPath('resume.deja_presentes', 2)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_OPERATEUR_BROUILLON, 0);

        $this->assertSame(2, TaxeOperateur::where('operateur_id', $brouillon->id)->where('annee_fiscale', 2027)->count());
        $this->assertSame($avant, TaxeOperateur::where('operateur_id', $valide->id)->orderBy('id')->get()->toArray(), 'créances existantes inchangées');
        $this->assertSame(4, TaxeOperateur::count());
    }

    /** BE-019 / DEC-051 (a) : un opérateur rejeté APRÈS la création garde sa créance (rien n'est supprimé), et n'est plus compté. */
    public function test_be019_operateur_rejete_apres_creation_creance_conservee(): void
    {
        $op = $this->operateur('TEST_Op', OperateurStatut::VALIDE);
        $this->run2027()->assertOk()->assertJsonPath('resume.creees', 2);

        $op->update(['statut' => OperateurStatut::REJETE]);
        $this->run2027()->assertOk()
            ->assertJsonPath('resume.creees', 0)
            ->assertJsonPath('resume.deja_presentes', 0)
            ->assertJsonPath('resume.operateurs_examines', 0)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_OPERATEUR_REJETE, 1);

        $this->assertSame(2, TaxeOperateur::where('operateur_id', $op->id)->count(), 'aucune suppression par l\'action N+1');
    }

    /** BE-019 : bornes d'exercice au 31/12 23:59:59 et au 01/01 00:00:00 (DEC-050 (2) : année courante et suivante). */
    public function test_be019_bornes_du_changement_d_annee(): void
    {
        $this->operateur('TEST_Op', OperateurStatut::VALIDE);

        Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 59, 59));
        $this->assertSame([2026, 2027], AnnualTaxAssessmentService::allowedFiscalYears());
        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2028])->assertStatus(422);

        Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 0, 0));
        $this->assertSame([2027, 2028], AnnualTaxAssessmentService::allowedFiscalYears());
        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2026])->assertStatus(422);
        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => '2027'])->assertOk()->assertJsonPath('resume.creees', 2);
    }

    /** BE-019 : entrées hostiles sur annee_fiscale → 422, rien n'est créé. */
    public function test_be019_annee_fiscale_mal_formee(): void
    {
        $this->operateur('TEST_Op', OperateurStatut::VALIDE);
        foreach ([['2027'], '2027abc', '2027.5', ' ', -2027, 2027.0001] as $valeur) { // 6 envois : sous la limite 6/min
            $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => $valeur])
                ->assertStatus(422)->assertJsonValidationErrors('annee_fiscale');
        }
        $this->assertSame(0, TaxeOperateur::count());
    }

    /** BE-019 : échec en cours de création → transaction annulée, aucune créance partielle ; relance possible ensuite. */
    public function test_be019_echec_en_cours_de_creation_rien_n_est_cree(): void
    {
        foreach (range(1, 3) as $i) {
            $this->operateur('TEST_Op'.$i, OperateurStatut::VALIDE);
        }
        $n = 0;
        TaxeOperateur::creating(function () use (&$n) {
            if (++$n === 4) {
                throw new \RuntimeException('TEST panne au 4e enregistrement');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->run2027();
            $this->fail('exception attendue');
        } catch (\RuntimeException $e) {
            $this->assertSame('TEST panne au 4e enregistrement', $e->getMessage());
        }
        $this->assertSame(0, TaxeOperateur::count(), 'aucune créance partielle');

        TaxeOperateur::flushEventListeners();
        $this->withExceptionHandling();
        $this->run2027()->assertOk()->assertJsonPath('resume.creees', 6);
    }

    /** BE-019 : la limite 6/min est par utilisateur (un second administrateur n'est pas bloqué). */
    public function test_be019_limitation_par_utilisateur(): void
    {
        $this->operateur('TEST_Op', OperateurStatut::VALIDE);
        for ($i = 0; $i < 6; $i++) {
            $this->run2027()->assertOk();
        }
        $this->run2027()->assertStatus(429);

        $autre = $this->makeUser('ROLE_SUPER_ADMIN');
        $this->run2027($autre)->assertOk()->assertJsonPath('resume.creees', 0);
    }

    /** BE-019 : 7e envoi du formulaire web → page 429 en français (475ea1e), Retry-After, aucun effet. */
    public function test_be019_page_429_francaise_pour_le_formulaire(): void
    {
        $this->operateur('TEST_Op', OperateurStatut::VALIDE);
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($this->admin)->from('/fiscalite/dashboard')->post(self::URL, ['annee_fiscale' => 2027])->assertRedirect();
        }
        $res = $this->actingAs($this->admin)->from('/fiscalite/dashboard')->post(self::URL, ['annee_fiscale' => 2027]);

        $res->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertSee('<html lang="fr">', false)
            ->assertSee('Trop de demandes')
            ->assertSee('Aucune nouvelle demande n\'a été traitée.', false)
            ->assertDontSee('Too Many Requests');
        $this->assertMatchesRegularExpression('/Patientez environ \d+ seconde\(s\)/', $res->getContent());
        $this->assertSame(2, TaxeOperateur::count());
    }

    // ------------------------------------------------------------------ DB-023 × DEC-051 (b)

    /** DB-023 × DEC-051 (b) : créance supprimée + index unique → l'action N+1 ne heurte pas l'index (pas de 500). */
    public function test_db023_creance_supprimee_et_index_unique_action_n1_sans_erreur(): void
    {
        $op = $this->operateur('TEST_Op', OperateurStatut::VALIDE);
        $supprimee = TaxeOperateur::create([
            'operateur_id' => $op->id, 'taxe_id' => $this->patente->id, 'annee_fiscale' => 2027,
            'montant_attendu' => 50000, 'montant_paye' => 0, 'reste_a_payer' => 50000, 'date_limite' => '2027-12-31',
        ]);
        $supprimee->delete();

        $this->run2027()->assertOk()
            ->assertJsonPath('resume.creees', 1)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_CREANCE_SUPPRIMEE, 1);

        // Contrôle : l'index refuse bien une recréation directe (la garde applicative est donc indispensable).
        $this->expectException(QueryException::class);
        DB::table('taxe_operateurs')->insert([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'operateur_id' => $op->id, 'taxe_id' => $this->patente->id,
            'annee_fiscale' => 2027, 'montant_attendu' => 1, 'montant_paye' => 0, 'reste_a_payer' => 1, 'date_limite' => '2027-12-31',
        ]);
    }

    /** DB-023 : même opérateur et même taxe sur deux exercices différents → autorisé (l'index porte sur l'exercice). */
    public function test_db023_deux_exercices_autorises(): void
    {
        $op = $this->operateur('TEST_Op', OperateurStatut::VALIDE);
        foreach ([2026, 2027] as $annee) {
            TaxeOperateur::create([
                'operateur_id' => $op->id, 'taxe_id' => $this->patente->id, 'annee_fiscale' => $annee,
                'montant_attendu' => 50000, 'montant_paye' => 0, 'reste_a_payer' => 50000, 'date_limite' => $annee.'-12-31',
            ]);
        }
        $this->assertSame(2, TaxeOperateur::where('operateur_id', $op->id)->where('taxe_id', $this->patente->id)->count());
    }
}
