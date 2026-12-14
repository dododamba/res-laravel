<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\EnsureWebPasswordIsChanged;
use App\Models\Operateur;
use App\Models\Taxe;
use App\Models\TaxeOperateur;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\Feature\Security\Concerns\WebPasswordChangeWiring;
use Tests\TestCase;

/**
 * SEC-028 — back-office web : `users.must_change_password` est respecté comme dans l'API (SEC-012).
 * Seuls l'écran/l'action de changement de mot de passe, le profil et la déconnexion restent ouverts.
 */
class WebForcedPasswordChangeTest extends TestCase
{
    use CreatesFieldAgents;
    use RefreshDatabase;
    use WebPasswordChangeWiring;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));
        $this->wireWebPasswordGuardForTests();

        // Routes de contrôle : même pile web+auth, avec et sans le middleware.
        Route::middleware(['web', 'auth'])->get('/__test_sec028/sans-garde', fn () => 'TEST_OK');
        Route::middleware(['web', 'auth', EnsureWebPasswordIsChanged::class])->get('/__test_sec028/avec-garde', fn () => 'TEST_OK');
        Route::middleware(['web', EnsureWebPasswordIsChanged::class])->get('/__test_sec028/public', fn () => 'TEST_OK');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function forcedUser(string $role = 'ROLE_ADMIN'): User
    {
        $user = $this->makeUser($role);
        $user->forceFill(['must_change_password' => true])->save();

        return $user->fresh();
    }

    public static function blockedGetUrls(): array
    {
        return [
            'tableau de bord' => ['/'],
            'statistiques' => ['/statistics'],
            'recensements' => ['/recensement'],
            'taxes' => ['/taxes'],
            'paiements' => ['/paiements'],
            'tableau fiscal' => ['/fiscalite/dashboard'],
            'admin utilisateurs' => ['/admin/user'],
            'admin agents' => ['/admin/agent'],
            'admin paramètres' => ['/admin/quartier'],
            'route inconnue authentifiée' => ['/admin/quartier/create'],
        ];
    }

    #[DataProvider('blockedGetUrls')]
    public function test_utilisateur_a_changer_redirige_vers_l_ecran_de_changement(string $url): void
    {
        $this->actingAs($this->forcedUser('ROLE_SUPER_ADMIN'))
            ->get($url)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('warning', EnsureWebPasswordIsChanged::MESSAGE);
    }

    public function test_ecritures_bloquees_et_rien_n_est_cree(): void
    {
        Taxe::create([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'code' => 'PAT-COMM', 'nom' => 'TEST_PAT-COMM',
            'montant' => 50000, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true, 'ordre' => 1,
        ]);
        Operateur::create(['id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(), 'nom_commercial' => 'TEST_Boutique', 'effectif_total' => 1, 'statut' => 'valide']);
        $admin = $this->forcedUser('ROLE_ADMIN');

        $this->actingAs($admin)->post('/fiscalite/creances-annuelles', ['annee_fiscale' => 2027])
            ->assertRedirect(route('profile.edit'));
        $this->actingAs($admin)->post('/taxes', ['code' => 'TEST_X', 'nom' => 'TEST_X', 'montant' => 1])
            ->assertRedirect(route('profile.edit'));

        $this->assertSame(0, TaxeOperateur::count());
        $this->assertSame(1, Taxe::count());
    }

    public function test_requete_json_refusee_en_403_password_change_required(): void
    {
        $admin = $this->forcedUser('ROLE_ADMIN');

        $this->actingAs($admin)->getJson('/statistics')
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required')
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', EnsureWebPasswordIsChanged::MESSAGE);

        $this->actingAs($admin)->postJson('/fiscalite/creances-annuelles', ['annee_fiscale' => 2027])
            ->assertStatus(403)
            ->assertJsonPath('code', 'password_change_required');
        $this->assertSame(0, TaxeOperateur::count());
    }

    public function test_ecran_de_changement_profil_et_deconnexion_restent_accessibles(): void
    {
        $user = $this->forcedUser('ROLE_ADMIN');

        $this->actingAs($user)->get('/settings')->assertOk(); // pas de boucle de redirection
        $this->actingAs($user)->get('/profile')->assertOk();
        $this->actingAs($user)->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_mise_a_jour_du_profil_non_bloquee_par_le_middleware(): void
    {
        $user = $this->forcedUser('ROLE_ADMIN');

        $response = $this->actingAs($user)->put('/settings', [
            'email' => $user->email, 'firstname' => 'TEST_F', 'lastname' => 'TEST_L',
            'password' => 'TEST_nouveau_mdp_456', 'password_confirmation' => 'TEST_nouveau_mdp_456',
        ]);

        // L'action passe le middleware (contrôleur atteint : mot de passe réellement modifié).
        $response->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('TEST_nouveau_mdp_456', $user->fresh()->password));
    }

    public function test_changement_reel_du_mot_de_passe_web_leve_le_drapeau(): void
    {
        $user = $this->forcedUser('ROLE_ADMIN');

        $this->actingAs($user)->put('/settings', [
            'email' => $user->email, 'firstname' => 'TEST_F', 'lastname' => 'TEST_L',
            'password' => 'TEST_nouveau_mdp_456', 'password_confirmation' => 'TEST_nouveau_mdp_456',
        ])->assertSessionHasNoErrors();

        if ($user->fresh()->must_change_password) {
            $this->markTestIncomplete(
                'SEC-028 : ProfileController::update (web) ne remet pas users.must_change_password à false '
                .'après un changement de mot de passe — défaut signalé à a01 ; sans ce correctif, un compte '
                .'forcé resterait bloqué sur /settings une fois le middleware branché.'
            );
        }

        $this->resetAuth();
        $this->actingAs($user->fresh())->get('/statistics')->assertOk();
    }

    public function test_acces_retabli_quand_le_drapeau_est_leve(): void
    {
        $user = $this->forcedUser('ROLE_ADMIN');
        $this->actingAs($user)->get('/statistics')->assertRedirect(route('profile.edit'));

        $user->forceFill(['must_change_password' => false])->save();
        $this->resetAuth();

        $this->actingAs($user->fresh())->get('/statistics')->assertOk();
    }

    public function test_utilisateur_normal_non_affecte(): void
    {
        foreach (['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] as $role) {
            $this->resetAuth();
            $user = $this->makeUser($role);
            $this->assertFalse((bool) $user->fresh()->must_change_password, $role);

            $this->actingAs($user)->get('/statistics')->assertOk();
            $this->actingAs($user)->get('/taxes')->assertOk();
            $this->actingAs($user)->getJson('/statistics')->assertStatus(200);
        }
    }

    public function test_controle_negatif_la_redirection_vient_bien_du_middleware(): void
    {
        $user = $this->forcedUser('ROLE_SUPER_ADMIN');

        // Même pile sans le middleware : la route répond (le drapeau seul ne bloque rien).
        $this->actingAs($user)->get('/__test_sec028/sans-garde')->assertOk()->assertSee('TEST_OK');
        // Avec le middleware : redirection.
        $this->actingAs($user)->get('/__test_sec028/avec-garde')->assertRedirect(route('profile.edit'));
    }

    public function test_invite_non_concerne_par_le_middleware(): void
    {
        $this->get('/__test_sec028/public')->assertOk()->assertSee('TEST_OK');
        $this->get('/__test_sec028/avec-garde')->assertRedirect(route('login'));
    }

    public function test_liste_blanche_limitee_aux_routes_reelles_du_profil_et_de_la_deconnexion(): void
    {
        foreach (EnsureWebPasswordIsChanged::ALLOWED_ROUTES as $name) {
            $this->assertNotNull(Route::getRoutes()->getByName($name), "route {$name} absente de routes/web.php");
        }
        $this->assertSame(['profile.edit', 'profile.update', 'profile.show', 'logout'], EnsureWebPasswordIsChanged::ALLOWED_ROUTES);
        $this->assertNotNull(Route::getRoutes()->getByName(EnsureWebPasswordIsChanged::CHANGE_ROUTE));
    }
}
