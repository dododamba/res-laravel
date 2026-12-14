<?php

namespace Tests\Feature\Security;

use App\Enums\AgentStatut;
use App\Http\Middleware\EnsureWebPasswordIsChanged;
use App\Models\Operateur;
use App\Models\Role;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\Feature\Security\Concerns\WebPasswordChangeWiring;
use Tests\TestCase;

/**
 * [BE-019 / DEC-044 / DEC-047 étape 3] Relecture a03 de la garde de l'action de masse
 * POST /fiscalite/creances-annuelles. Complète tests/Feature/Backend/AnnualTaxAssessmentTest.php
 * (fonctionnel, ENQUETEUR/SUPERVISEUR/AGENT_FISCAL, invité, présence des middlewares) sans le dupliquer :
 * capacité de policy dédiée, rôles terrain restants et slug exact, comptes coupés en cours de session,
 * CSRF réellement appliqué, inaccessibilité par jeton API, changement de mot de passe forcé (SEC-028).
 */
class AnnualAssessmentGuardTest extends TestCase
{
    use CreatesFieldAgents;
    use RefreshDatabase;
    use WebPasswordChangeWiring;

    private const URL = '/fiscalite/creances-annuelles';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));

        Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_PAT-COMM',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
        Operateur::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Boutique', 'effectif_total' => 1, 'statut' => 'valide',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function nonAdminRoles(): array
    {
        return [['ROLE_ENQUETEUR'], ['ROLE_CHEF_CARRE'], ['ROLE_DELEGUE'], ['ROLE_SUPERVISEUR'], ['ROLE_AGENT_FISCAL'], ['ROLE_USER']];
    }

    public function test_capacite_dediee_assess_fiscal_year_reservee_aux_administrateurs(): void
    {
        foreach (['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] as $slug) {
            $this->assertTrue(Gate::forUser($this->makeUser($slug))->allows('assessFiscalYear', Taxe::class), $slug);
        }
        foreach (array_column(self::nonAdminRoles(), 0) as $slug) {
            $this->assertFalse(Gate::forUser($this->makeUser($slug))->allows('assessFiscalYear', Taxe::class), $slug);
        }

        // Sans aucun rôle.
        $sansRole = User::create([
            'id' => (string) Str::uuid(), 'email' => 'test_sans_role@test.local', 'password' => bcrypt('TEST_password123'),
            'firstname' => 'TEST_', 'lastname' => 'TEST_SansRole', 'is_verified' => true, 'is_active' => true, 'status' => 'active',
        ]);
        $this->assertFalse(Gate::forUser($sansRole)->allows('assessFiscalYear', Taxe::class));

        // SEC-020 : un libellé « Administrateur » avec un slug différent ne donne aucun droit.
        $leurre = Role::create(['id' => (string) Str::uuid(), 'slug' => 'ROLE_ADMIN_TERRAIN', 'name' => 'ROLE_ADMIN', 'description' => 'TEST_leurre']);
        $sansRole->roles()->attach($leurre->id);
        $this->assertFalse(Gate::forUser($sansRole->fresh())->allows('assessFiscalYear', Taxe::class));
    }

    #[DataProvider('nonAdminRoles')]
    public function test_role_non_administrateur_refuse_en_formulaire_web_et_rien_n_est_cree(string $role): void
    {
        $this->actingAs($this->makeUser($role))
            ->from('/fiscalite/dashboard')
            ->post(self::URL, ['annee_fiscale' => 2027])
            ->assertForbidden();

        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_administrateur_dont_l_agent_est_suspendu_perd_la_session_sans_rien_creer(): void
    {
        [$admin, $agent] = $this->fieldAgent('ROLE_ADMIN');
        $agent->update(['statut' => AgentStatut::SUSPENDU]);

        $this->actingAs($admin)->post(self::URL, ['annee_fiscale' => 2027])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->resetAuth();
        $this->actingAs($admin->fresh())->postJson(self::URL, ['annee_fiscale' => 2027])->assertStatus(401);

        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_administrateur_desactive_perd_la_session_sans_rien_creer(): void
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');
        $admin->forceFill(['is_active' => false])->save();

        $this->actingAs($admin->fresh())->post(self::URL, ['annee_fiscale' => 2027])->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_jeton_api_d_un_administrateur_ne_permet_pas_l_action_web(): void
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        // Garde `auth` = session web : un Bearer Sanctum seul n'ouvre pas le back-office.
        $this->postJson(self::URL, ['annee_fiscale' => 2027], ['Authorization' => 'Bearer '.$this->tokenFor($admin)])
            ->assertStatus(401);

        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_methode_get_refusee(): void
    {
        $this->actingAs($this->makeUser('ROLE_ADMIN'))->get(self::URL)->assertStatus(405);
        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_csrf_reellement_applique_sans_jeton_419_avec_jeton_ok(): void
    {
        // Laravel désactive la vérification CSRF pendant les tests unitaires : on la réactive pour ce test.
        $this->app->bind(ValidateCsrfToken::class, StrictCsrfForTests::class);
        $admin = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($admin)->post(self::URL, ['annee_fiscale' => 2027])->assertStatus(419);
        $this->actingAs($admin)->post(self::URL, ['annee_fiscale' => 2027, '_token' => 'TEST_jeton_forge'])->assertStatus(419);
        $this->assertSame(0, TaxeOperateur::count());

        // Contrôle positif : avec le jeton de session, l'action passe (preuve que le refus vient bien du CSRF).
        $this->actingAs($admin)
            ->withSession(['_token' => 'TEST_csrf_token_valide'])
            ->from('/fiscalite/dashboard')
            ->post(self::URL, ['annee_fiscale' => 2027, '_token' => 'TEST_csrf_token_valide'])
            ->assertRedirect('/fiscalite/dashboard');
        $this->assertSame(1, TaxeOperateur::count());
    }

    public function test_administrateur_a_mot_de_passe_force_refuse(): void
    {
        // Garde conditionnelle : se lève d'elle-même dès que a01 branche le middleware (aucune édition requise).
        if (! $this->webPasswordGuardIsWired()) {
            $this->markTestIncomplete(
                'SEC-028 : EnsureWebPasswordIsChanged (a03) existe mais n\'est pas encore branché sur le groupe web '
                .'authentifié (alias bootstrap/app.php + routes/web.php, a01).'
            );
        }

        $admin = $this->makeUser('ROLE_ADMIN');
        $admin->forceFill(['must_change_password' => true])->save(); // DB-021 : hors $fillable
        $admin = $admin->fresh();

        // Formulaire web : renvoyé vers l'écran de changement, rien n'est créé.
        $this->actingAs($admin)->post(self::URL, ['annee_fiscale' => 2027])
            ->assertRedirect(route(EnsureWebPasswordIsChanged::CHANGE_ROUTE))
            ->assertSessionHas('warning');
        // JSON : 403 avec le même code que l'API.
        $this->actingAs($admin)->postJson(self::URL, ['annee_fiscale' => 2027])
            ->assertStatus(403)
            ->assertJsonPath('code', EnsureWebPasswordIsChanged::CODE);
        $this->assertSame(0, TaxeOperateur::count());
    }
}

/** ValidateCsrfToken sans le contournement « tests unitaires » du framework. */
class StrictCsrfForTests extends ValidateCsrfToken
{
    protected function runningUnitTests()
    {
        return false;
    }
}
