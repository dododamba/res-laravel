<?php

namespace Tests\Feature\Verification;

use App\Http\Middleware\EnsureWebPasswordIsChanged;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\Concerns\CreatesFieldAgents;
use Tests\TestCase;

/**
 * Vérification a11 (V3 Lot 3A) — SEC-028 / BE-040, SANS le câblage simulé des tests a03
 * (`WebPasswordChangeWiring`) : on teste le branchement réel (`4f35d62`) et le rendu réel de
 * `/settings` (`b41dc22`) pour un compte au mot de passe imposé (suggestion a10) :
 * bandeau présent, section mot de passe obligatoire en tête, liens de navigation absents ;
 * puis, après un vrai changement (BE-040 `3b80e28`), navigation rétablie.
 */
class Sec028SettingsScreenTest extends TestCase
{
    use CreatesFieldAgents;
    use RefreshDatabase;

    /** Routes de navigation du back-office qui ne doivent pas être proposées à un compte forcé. */
    private const NAV_ROUTES = ['dashboard', 'statistics.index', 'recensement.index', 'maison.index', 'operateur.index',
        'taxes.index', 'paiements.index', 'fiscalite.dashboard', 'user.index', 'agent.index', 'quartier.index', 'audit.index'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 12, 14, 10));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(bool $forced): User
    {
        $user = $this->makeUser('ROLE_SUPER_ADMIN');
        $user->forceFill(['must_change_password' => $forced])->save();

        return $user->fresh();
    }

    private function navHref(string $route): string
    {
        return 'href="'.route($route).'"';
    }

    public function test_branchement_reel_password_changed_web_juste_apres_account_active_web(): void
    {
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $mw = $route->middleware();
            $pos = array_search('account.active.web', $mw, true);
            if ($pos === false) {
                continue;
            }
            $checked++;
            $this->assertSame('password.changed.web', $mw[$pos + 1] ?? null, 'Route sans garde SEC-028 : '.$route->uri());
        }
        $this->assertGreaterThan(50, $checked, 'Le groupe web authentifié doit couvrir l\'ensemble du back-office.');

        // Comportement réel (aucune simulation de câblage) : redirection vers /settings.
        $this->actingAs($this->admin(true))->get('/statistics')
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('warning', EnsureWebPasswordIsChanged::MESSAGE);
    }

    public function test_settings_compte_force_bandeau_champ_obligatoire_en_tete_et_navigation_absente(): void
    {
        $html = $this->actingAs($this->admin(true))->get('/settings')->assertOk()->getContent();

        $this->assertStringContainsString('Changement de mot de passe requis', $html);
        $this->assertStringContainsString('Nouveau mot de passe (obligatoire)', $html);
        $this->assertStringContainsString('Changer mon mot de passe', $html);
        $this->assertMatchesRegularExpression('/<input type="password" id="password" name="password"[^>]*\brequired\b/s', $html);
        $this->assertLessThan(
            strpos($html, "1. Informations d'identité"),
            strpos($html, 'Nouveau mot de passe (obligatoire)'),
            'La section mot de passe imposée doit précéder le reste du formulaire.'
        );
        // Section optionnelle absente (pas de double champ « password »).
        $this->assertStringNotContainsString('Modification optionnelle du Mot de Passe', $html);
        $this->assertSame(1, substr_count($html, 'name="password"'));

        foreach (self::NAV_ROUTES as $name) {
            $this->assertStringNotContainsString($this->navHref($name), $html, "Lien de navigation $name proposé à un compte forcé");
        }
        // Restent : profil et déconnexion.
        $this->assertStringContainsString($this->navHref('profile.show'), $html);
        $this->assertStringContainsString('logout', $html);
    }

    public function test_temoin_compte_normal_meme_role_navigation_presente_sans_bandeau(): void
    {
        $html = $this->actingAs($this->admin(false))->get('/settings')->assertOk()->getContent();

        $this->assertStringNotContainsString('Changement de mot de passe requis', $html);
        $this->assertStringNotContainsString('Changer mon mot de passe', $html);
        $this->assertStringContainsString('Modification optionnelle du Mot de Passe', $html);
        foreach (['dashboard', 'statistics.index', 'fiscalite.dashboard', 'user.index'] as $name) {
            $this->assertStringContainsString($this->navHref($name), $html, "Témoin : lien $name attendu pour un compte normal");
        }
    }

    public function test_apres_vrai_changement_bandeau_disparait_et_navigation_retablie(): void
    {
        $user = $this->admin(true);

        $this->actingAs($user)->put('/settings', [
            'email' => $user->email, 'firstname' => 'TEST_F', 'lastname' => 'TEST_L',
            'password' => 'TEST_nouveau_mdp_789', 'password_confirmation' => 'TEST_nouveau_mdp_789',
        ])->assertSessionHasNoErrors();

        $this->assertFalse((bool) $user->fresh()->must_change_password);
        $this->resetAuth();
        $html = $this->actingAs($user->fresh())->get('/settings')->assertOk()->getContent();
        $this->assertStringNotContainsString('Changement de mot de passe requis', $html);
        $this->assertStringContainsString($this->navHref('statistics.index'), $html);
        $this->actingAs($user->fresh())->get('/statistics')->assertOk();
    }

    public function test_formulaire_sans_mot_de_passe_ne_leve_pas_le_drapeau(): void
    {
        $user = $this->admin(true);

        $this->actingAs($user)->put('/settings', [
            'email' => $user->email, 'firstname' => 'TEST_F', 'lastname' => 'TEST_L',
        ]);

        $this->assertTrue((bool) $user->fresh()->must_change_password);
        $this->resetAuth();
        $this->actingAs($user->fresh())->get('/statistics')->assertRedirect(route('profile.edit'));
    }
}
