<?php

namespace Tests\Feature\Backend;

use App\Models\Parameters\Fonction;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-023 : connexion web (message uniforme, pas de compteur, pas de verrou déclenchable
 * par un tiers), révocation des jetons au changement de mot de passe, garde hiérarchique web.
 */
class WebLoginAndAccountSecurityTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private const MESSAGE = 'Ces identifiants ne correspondent pas à nos enregistrements.';

    private function login(string $email, string $password, string $ip = '10.0.0.1')
    {
        $this->app['auth']->forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from('/login')->post('/login', ['email' => $email, 'password' => $password]);
    }

    public function test_message_identique_compte_inconnu_ou_mauvais_mot_de_passe_sans_compteur(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');

        $inconnu = $this->login('test_inconnu@test.local', 'x');
        $mauvais = $this->login($user->email, 'mauvais');

        $inconnu->assertSessionHasErrors(['email' => self::MESSAGE]);
        $mauvais->assertSessionHasErrors(['email' => self::MESSAGE]);
        $this->assertStringNotContainsString('tentative', json_encode(session('errors')->all()));
    }

    public function test_pas_de_verrou_persistant_et_tiers_ne_bloque_pas_le_compte(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');

        foreach (range(1, 6) as $i) {
            $this->login($user->email, 'mauvais', '10.6.6.6');
        }
        $user->refresh();
        $this->assertFalse((bool) $user->is_locked);
        $this->assertSame(0, (int) $user->login_attempts);

        // L'attaquant (même IP) est freiné, même avec le bon mot de passe.
        $this->login($user->email, 'TEST_password123', '10.6.6.6')
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        // L'agent légitime, depuis une autre IP, se connecte.
        $this->login($user->email, 'TEST_password123', '10.0.0.2')->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_changement_mot_de_passe_profil_api_revoque_les_autres_jetons(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $courant = $this->tokenFor($user);
        $autre = $this->tokenFor($user);

        $this->withToken($courant)->post('/api/v1/auth/profile', [
            'email' => $user->email, 'password' => 'TESTnouveau2026', 'password_confirmation' => 'TESTnouveau2026',
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertNotNull(PersonalAccessToken::findToken($courant));
        $this->assertNull(PersonalAccessToken::findToken($autre));
    }

    public function test_changement_mot_de_passe_par_un_admin_web_revoque_tous_les_jetons(): void
    {
        $superAdmin = $this->makeUser('ROLE_SUPER_ADMIN');
        $cible = $this->makeUser('ROLE_ENQUETEUR');
        $this->tokenFor($cible);
        $this->tokenFor($cible);

        $this->actingAs($superAdmin)->put("/admin/user/{$cible->id}", [
            'email' => $cible->email, 'status' => 'active', 'is_active' => 1,
            'password' => 'TESTnouveau2026', 'password_confirmation' => 'TESTnouveau2026',
            'roles' => [$this->role('ROLE_ENQUETEUR')->id],
        ])->assertRedirect();

        $this->assertTrue(Hash::check('TESTnouveau2026', $cible->fresh()->password));
        $this->assertSame(0, $cible->tokens()->count());
    }

    public function test_sans_changement_de_mot_de_passe_les_jetons_restent(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $this->tokenFor($user);
        $user->update(['firstname' => 'TEST_Autre']);
        $this->assertSame(1, $user->tokens()->count());
    }

    private function adminWeb(): User
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        // Le groupe web « admin » exige PARAM_VIEW ; la gestion des comptes exige USER_MANAGE.
        foreach (['USER_MANAGE', 'PARAM_VIEW'] as $name) {
            $perm = Permission::firstOrCreate(['name' => $name], ['id' => (string) Str::uuid(), 'category' => 'TEST']);
            $this->role('ROLE_ADMIN')->permissions()->syncWithoutDetaching([$perm->id]);
        }

        return $admin->fresh();
    }

    /** Le refus doit venir de la garde hiérarchique, pas d'un autre contrôle. */
    private function assertDeniedByHierarchy($response): void
    {
        $response->assertForbidden();
        $this->assertStringContainsString('super-administrateur', (string) $response->exception?->getMessage());
    }

    public function test_hierarchie_web_admin_ne_touche_pas_un_super_admin(): void
    {
        $admin = $this->adminWeb();
        $superAdmin = $this->makeUser('ROLE_SUPER_ADMIN');
        $hash = $superAdmin->password;

        $this->assertDeniedByHierarchy($this->actingAs($admin)->put("/admin/user/{$superAdmin->id}", [
            'email' => $superAdmin->email, 'status' => 'active', 'is_active' => 1,
            'password' => 'TESTpirate2026', 'password_confirmation' => 'TESTpirate2026',
            'roles' => [$this->role('ROLE_SUPER_ADMIN')->id],
        ]));
        $this->assertSame($hash, $superAdmin->fresh()->password);

        $this->assertDeniedByHierarchy($this->actingAs($admin)->delete("/admin/user/{$superAdmin->id}"));
        $this->assertNotNull(User::find($superAdmin->id));
    }

    public function test_hierarchie_web_admin_ne_s_attribue_pas_super_admin(): void
    {
        $admin = $this->adminWeb();
        $superRole = $this->role('ROLE_SUPER_ADMIN');

        // Auto-promotion refusée.
        $this->assertDeniedByHierarchy($this->actingAs($admin)->put("/admin/user/{$admin->id}", [
            'email' => $admin->email, 'status' => 'active', 'is_active' => 1,
            'roles' => [$this->role('ROLE_ADMIN')->id, $superRole->id],
        ]));
        $this->assertFalse($admin->fresh()->roles()->where('slug', 'ROLE_SUPER_ADMIN')->exists());

        // Création d'un super-admin refusée.
        $this->assertDeniedByHierarchy($this->actingAs($admin)->post('/admin/user', [
            'email' => 'test_nouveau_sa@test.local', 'firstname' => 'TEST', 'lastname' => 'TEST', 'status' => 'active', 'is_active' => 1,
            'password' => 'TESTnouveau2026', 'password_confirmation' => 'TESTnouveau2026', 'roles' => [$superRole->id],
        ]));
        $this->assertFalse(User::where('email', 'test_nouveau_sa@test.local')->exists());

        // Un admin peut toujours gérer un enquêteur.
        $agent = $this->makeUser('ROLE_ENQUETEUR');
        $this->actingAs($admin)->put("/admin/user/{$agent->id}", [
            'email' => $agent->email, 'firstname' => 'TEST_Modifie', 'status' => 'active', 'is_active' => 1,
            'roles' => [$this->role('ROLE_ENQUETEUR')->id],
        ])->assertRedirect();
        $this->assertSame('TEST_Modifie', $agent->fresh()->firstname);
    }

    public function test_hierarchie_web_agent_de_fonction_super_admin_refuse(): void
    {
        $admin = $this->adminWeb();
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_SA', 'code' => 'SUPER_ADMIN', 'slug' => 'test-sa']);

        $this->assertDeniedByHierarchy($this->actingAs($admin)->post('/admin/agent', [
            'prenom' => 'TEST', 'nom' => 'TEST', 'email' => 'test_agent_sa@test.local', 'telephone' => '66000000',
            'fonction_id' => $fonction->id, 'sexe' => 'M', 'matricule' => 'TEST-SA-1',
        ]));
        $this->assertFalse(User::where('email', 'test_agent_sa@test.local')->exists());
    }
}
