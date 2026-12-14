<?php

namespace Tests\Feature\Backend;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * BE-040 : PUT /settings (ProfileController::update) doit lever users.must_change_password
 * après un changement réel du mot de passe, et rendre ce changement obligatoire tant que
 * le drapeau est vrai (sinon un compte forcé resterait bloqué par SEC-028).
 */
class ForcedPasswordChangeProfileTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private const OLD_PASSWORD = 'TEST_password123';

    private function forcedUser(): User
    {
        $user = $this->makeUser('ROLE_ADMIN');
        $user->forceFill(['must_change_password' => true])->save();

        return $user->fresh();
    }

    private function payload(User $user, array $extra = []): array
    {
        return array_merge([
            'email' => $user->email,
            'firstname' => 'TEST_Prenom',
            'lastname' => 'TEST_Nom',
        ], $extra);
    }

    public function test_nouveau_mot_de_passe_leve_le_drapeau(): void
    {
        $user = $this->forcedUser();

        $this->actingAs($user)->put('/settings', $this->payload($user, [
            'password' => 'TEST_nouveau_mdp_789',
            'password_confirmation' => 'TEST_nouveau_mdp_789',
        ]))->assertSessionHasNoErrors()->assertRedirect(route('profile.show'));

        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->must_change_password);
        $this->assertTrue(Hash::check('TEST_nouveau_mdp_789', $fresh->password));
        $this->assertFalse(Hash::check(self::OLD_PASSWORD, $fresh->password));
    }

    public function test_mot_de_passe_identique_refuse_et_drapeau_conserve(): void
    {
        $user = $this->forcedUser();
        $hashAvant = $user->password;

        $this->actingAs($user)->from('/settings')->put('/settings', $this->payload($user, [
            'password' => self::OLD_PASSWORD,
            'password_confirmation' => self::OLD_PASSWORD,
        ]))->assertRedirect('/settings')
            ->assertSessionHasErrors(['password' => 'Le nouveau mot de passe doit être différent du mot de passe actuel.']);

        $fresh = $user->fresh();
        $this->assertTrue((bool) $fresh->must_change_password);
        $this->assertSame($hashAvant, $fresh->password);
        $this->assertNotSame('TEST_Prenom', $fresh->firstname, 'aucune écriture partielle');
    }

    public function test_mot_de_passe_obligatoire_tant_que_le_drapeau_est_vrai(): void
    {
        $user = $this->forcedUser();

        $this->actingAs($user)->from('/settings')->put('/settings', $this->payload($user))
            ->assertRedirect('/settings')
            ->assertSessionHasErrors(['password' => 'Vous devez définir un nouveau mot de passe avant de continuer.']);

        $this->assertTrue((bool) $user->fresh()->must_change_password);
    }

    public function test_confirmation_differente_refusee_et_drapeau_conserve(): void
    {
        $user = $this->forcedUser();

        $this->actingAs($user)->from('/settings')->put('/settings', $this->payload($user, [
            'password' => 'TEST_nouveau_mdp_789',
            'password_confirmation' => 'TEST_autre_mdp_000',
        ]))->assertSessionHasErrors('password');

        $this->assertTrue((bool) $user->fresh()->must_change_password);
    }

    public function test_compte_non_force_peut_modifier_son_profil_sans_mot_de_passe(): void
    {
        $user = $this->makeUser('ROLE_ADMIN');
        $hashAvant = $user->password;

        $this->actingAs($user)->put('/settings', $this->payload($user))
            ->assertSessionHasNoErrors()->assertRedirect(route('profile.show'));

        $fresh = $user->fresh();
        $this->assertSame('TEST_Prenom', $fresh->firstname);
        $this->assertSame($hashAvant, $fresh->password);
        $this->assertFalse((bool) $fresh->must_change_password);
    }

    public function test_compte_non_force_change_son_mot_de_passe_sans_effet_sur_le_drapeau(): void
    {
        $user = $this->makeUser('ROLE_ADMIN');

        $this->actingAs($user)->put('/settings', $this->payload($user, [
            'password' => 'TEST_nouveau_mdp_789',
            'password_confirmation' => 'TEST_nouveau_mdp_789',
        ]))->assertSessionHasNoErrors();

        $fresh = $user->fresh();
        $this->assertFalse((bool) $fresh->must_change_password);
        $this->assertTrue(Hash::check('TEST_nouveau_mdp_789', $fresh->password));
    }
}
