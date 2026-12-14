<?php

namespace Tests\Feature\Backend;

use App\Enums\TaxeStatut;
use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use App\Services\AnnualTaxAssessmentService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-019 / BE-020 / DEC-044 : création MANUELLE, par un administrateur, des créances de l'exercice N+1.
 * Idempotente, ne modifie aucune créance existante ni aucun autre exercice, refuse un exercice passé.
 */
class AnnualTaxAssessmentTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private const URL = '/fiscalite/creances-annuelles';

    private User $admin;

    private Operateur $boutique;

    private Operateur $bar;

    private Operateur $archive;

    private Taxe $patente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        $this->admin = $this->makeUser('ROLE_ADMIN');

        $this->patente = $this->taxe('PAT-COMM', 50000, 1);
        $this->taxe('TAX-SALU', 10000, 2);
        $this->taxe('LIC-BOIS', 30000, 3);
        $this->taxe('TEST-INACTIVE', 99999, 4, false);

        $this->boutique = $this->operateur('TEST_Boutique');   // PAT-COMM + TAX-SALU
        $this->bar = $this->operateur('TEST_Bar du coin');     // PAT-COMM + TAX-SALU + LIC-BOIS
        $this->archive = $this->operateur('TEST_Archive');
        $this->archive->delete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function taxe(string $code, int $montant, int $ordre, bool $actif = true): Taxe
    {
        return Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => $code, 'nom' => 'TEST_'.$code,
            'montant' => $montant, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => $actif, 'ordre' => $ordre,
        ]);
    }

    private function operateur(string $nom): Operateur
    {
        return Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => $nom, 'effectif_total' => 1,
        ]);
    }

    private function creance(Operateur $op, int $annee, float $montant, array $extra = []): TaxeOperateur
    {
        return TaxeOperateur::create(array_merge([
            'operateur_id' => $op->id, 'taxe_id' => $this->patente->id, 'annee_fiscale' => $annee,
            'montant_attendu' => $montant, 'montant_paye' => 0, 'reste_a_payer' => $montant,
            'date_limite' => Carbon::create($annee, 12, 31), 'statut' => TaxeStatut::A_PAYER,
        ], $extra));
    }

    public function test_admin_cree_les_creances_manquantes_de_l_exercice_suivant_sans_toucher_l_existant(): void
    {
        $courante = $this->creance($this->boutique, 2026, 50000);
        $courante->forceFill(['updated_at' => Carbon::create(2026, 6, 1)])->saveQuietly();
        $dejaLa = $this->creance($this->bar, 2027, 12345); // montant atypique : ne doit pas être recalculé
        $dejaLa->forceFill(['updated_at' => Carbon::create(2026, 11, 1)])->saveQuietly();
        $avant2026 = TaxeOperateur::where('annee_fiscale', 2026)->get()->toArray();

        $res = $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2027])->assertOk();

        $res->assertJsonPath('resume.annee_fiscale', 2027)
            ->assertJsonPath('resume.taxes_actives', 3)
            ->assertJsonPath('resume.operateurs_examines', 2)
            ->assertJsonPath('resume.creees', 4)
            ->assertJsonPath('resume.deja_presentes', 1)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_OPERATEUR_ARCHIVE, 1)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_AUCUNE_TAXE_APPLICABLE, 0);

        // Exercice courant strictement inchangé.
        $this->assertSame($avant2026, TaxeOperateur::where('annee_fiscale', 2026)->get()->toArray());
        // Créance 2027 préexistante non modifiée.
        $dejaLa->refresh();
        $this->assertSame(12345.0, (float) $dejaLa->montant_attendu);
        $this->assertSame('2026-11-01', $dejaLa->updated_at->toDateString());

        $nouvelles = TaxeOperateur::where('annee_fiscale', 2027)->where('id', '!=', $dejaLa->id)->get();
        $this->assertCount(4, $nouvelles);
        foreach ($nouvelles as $c) {
            $this->assertSame('2027-12-31', $c->date_limite->toDateString());
            $this->assertSame(TaxeStatut::A_PAYER, $c->statut);
            $this->assertEquals($c->montant_attendu, $c->reste_a_payer);
        }
        $this->assertSame(0, TaxeOperateur::where('operateur_id', $this->archive->id)->count(), 'opérateur archivé ignoré');
        $this->assertSame(3, TaxeOperateur::where('operateur_id', $this->bar->id)->where('annee_fiscale', 2027)->count());
    }

    public function test_idempotent_un_second_lancement_ne_cree_rien(): void
    {
        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2027])->assertOk()->assertJsonPath('resume.creees', 5);
        $ids = TaxeOperateur::orderBy('id')->pluck('updated_at', 'id')->all();

        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2027])
            ->assertOk()
            ->assertJsonPath('resume.creees', 0)
            ->assertJsonPath('resume.deja_presentes', 5);

        $this->assertEquals($ids, TaxeOperateur::orderBy('id')->pluck('updated_at', 'id')->all());
    }

    public function test_creance_supprimee_pour_l_exercice_n_est_pas_recreee(): void
    {
        $this->creance($this->boutique, 2027, 50000)->delete();

        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2027])
            ->assertOk()
            ->assertJsonPath('resume.creees', 4)
            ->assertJsonPath('resume.ignorees.'.AnnualTaxAssessmentService::IGNORE_CREANCE_SUPPRIMEE, 1);

        $this->assertSame(0, TaxeOperateur::where('operateur_id', $this->boutique->id)->where('taxe_id', $this->patente->id)->count());
    }

    public function test_non_administrateur_refuse_403_et_rien_n_est_cree(): void
    {
        foreach (['ROLE_ENQUETEUR', 'ROLE_SUPERVISEUR', 'ROLE_AGENT_FISCAL'] as $slug) {
            $this->resetAuth();
            $this->actingAs($this->makeUser($slug))->postJson(self::URL, ['annee_fiscale' => 2027])->assertForbidden();
        }

        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_invite_redirige_vers_la_connexion(): void
    {
        $this->post(self::URL, ['annee_fiscale' => 2027])->assertRedirect('/login');
        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_exercice_passe_ou_trop_lointain_refuse(): void
    {
        foreach ([2025, 2028, 'abc', null] as $annee) {
            $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => $annee])
                ->assertStatus(422)
                ->assertJsonValidationErrors('annee_fiscale');
        }

        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_exercice_en_cours_accepte_au_premier_janvier(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 1, 8));

        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2027])->assertOk()->assertJsonPath('resume.creees', 5);
        $this->actingAs($this->admin)->postJson(self::URL, ['annee_fiscale' => 2026])->assertStatus(422);
    }

    public function test_formulaire_web_redirection_avec_message_flash(): void
    {
        $this->actingAs($this->admin)
            ->from('/fiscalite/dashboard')
            ->post(self::URL, ['annee_fiscale' => 2027])
            ->assertRedirect('/fiscalite/dashboard')
            ->assertSessionHas('success', 'Exercice 2027 : 5 créance(s) créée(s), 0 déjà présente(s), 0 opérateur(s) sans taxe applicable.')
            ->assertSessionHas('creances_annuelles.creees', 5);
    }

    public function test_route_web_post_avec_protection_csrf_et_authentification(): void
    {
        $route = Route::getRoutes()->getByName('fiscalite.creances-annuelles.store');

        $this->assertSame(['POST'], $route->methods());
        $middleware = $route->gatherMiddleware();
        $this->assertContains('web', $middleware, 'groupe web : session + VerifyCsrfToken');
        $this->assertContains('auth', $middleware);
        $this->assertContains('account.active.web', $middleware);
    }

    public function test_aucune_tache_planifiee_ne_cree_de_creances(): void
    {
        $this->artisan('schedule:list')->assertSuccessful();
        $events = app(Schedule::class)->events();
        foreach ($events as $event) {
            $this->assertStringNotContainsString('creances', (string) $event->command.$event->description);
        }
        $this->assertSame(0, TaxeOperateur::count());
    }
}
