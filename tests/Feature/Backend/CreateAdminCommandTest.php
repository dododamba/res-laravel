<?php

namespace Tests\Feature\Backend;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * OPS-014 : commande artisan de création du super-administrateur initial.
 */
class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'TESTmotdepasse2026';

    private function roleSuperAdmin(): Role
    {
        return Role::firstOrCreate(['slug' => 'ROLE_SUPER_ADMIN'], ['id' => (string) Str::uuid(), 'name' => 'Super Administrateur', 'description' => 'TEST_']);
    }

    public function test_cree_un_super_admin_avec_option_password(): void
    {
        $this->roleSuperAdmin();

        $this->artisan('app:create-admin', [
            'email' => 'test_admin@test.local', '--firstname' => 'TEST_Prenom', '--lastname' => 'TEST_Nom', '--password' => self::PASSWORD,
        ])->expectsOutputToContain('Super-administrateur créé')->doesntExpectOutputToContain(self::PASSWORD)->assertSuccessful();

        $user = User::where('email', 'test_admin@test.local')->firstOrFail();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertTrue($user->roles()->where('slug', 'ROLE_SUPER_ADMIN')->exists());
        $this->assertTrue((bool) $user->is_active);

        // Connexion API possible avec ce compte.
        $this->postJson('/api/v1/auth/login', ['email' => 'test_admin@test.local', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_saisie_masquee_avec_confirmation(): void
    {
        $this->roleSuperAdmin();

        $this->artisan('app:create-admin', ['email' => 'test_admin2@test.local'])
            ->expectsQuestion('Prénom', 'TEST_P')
            ->expectsQuestion('Nom', 'TEST_N')
            ->expectsQuestion('Mot de passe (12 caractères minimum, lettres et chiffres)', self::PASSWORD)
            ->expectsQuestion('Confirmez le mot de passe', self::PASSWORD)
            ->assertSuccessful();

        $this->assertTrue(Hash::check(self::PASSWORD, User::where('email', 'test_admin2@test.local')->value('password')));
    }

    public function test_confirmation_differente_refusee(): void
    {
        $this->roleSuperAdmin();

        $this->artisan('app:create-admin', ['email' => 'test_admin3@test.local', '--firstname' => 'A', '--lastname' => 'B'])
            ->expectsQuestion('Mot de passe (12 caractères minimum, lettres et chiffres)', self::PASSWORD)
            ->expectsQuestion('Confirmez le mot de passe', 'autre')
            ->assertFailed();

        $this->assertFalse(User::where('email', 'test_admin3@test.local')->exists());
    }

    public function test_refuse_si_email_existe_et_ne_modifie_rien(): void
    {
        $this->roleSuperAdmin();
        $existant = User::create(['email' => 'test_exist@test.local', 'password' => 'TESTancien123456', 'firstname' => 'TEST', 'lastname' => 'TEST']);
        $hash = $existant->fresh()->password;

        $this->artisan('app:create-admin', ['email' => 'test_exist@test.local', '--firstname' => 'X', '--lastname' => 'Y', '--password' => self::PASSWORD])
            ->assertFailed();

        $this->assertSame($hash, $existant->fresh()->password);
        $this->assertFalse($existant->fresh()->roles()->where('slug', 'ROLE_SUPER_ADMIN')->exists());
    }

    public function test_refuse_mot_de_passe_faible_et_role_absent(): void
    {
        $this->artisan('app:create-admin', ['email' => 'test_norole@test.local', '--firstname' => 'X', '--lastname' => 'Y', '--password' => self::PASSWORD])
            ->assertFailed();
        $this->assertFalse(User::where('email', 'test_norole@test.local')->exists());

        $this->roleSuperAdmin();
        $this->artisan('app:create-admin', ['email' => 'test_weak@test.local', '--firstname' => 'X', '--lastname' => 'Y', '--password' => '12345678'])
            ->assertFailed();
        $this->assertFalse(User::where('email', 'test_weak@test.local')->exists());
    }
}
