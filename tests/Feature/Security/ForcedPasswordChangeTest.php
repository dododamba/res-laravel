<?php

namespace Tests\Feature\Security;

use App\Models\Parameters\Fonction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-012 / DB-021 — changement de mot de passe forcé côté API (403 password_change_required).
 */
class ForcedPasswordChangeTest extends TestCase
{
    use CreatesSecurityActors, RefreshDatabase;

    private function agentCreeParAdmin(): array
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');
        $fonction = Fonction::firstOrCreate(['code' => 'ENQUETEUR'], ['id' => (string) Str::uuid(), 'nom' => 'TEST_Enq', 'slug' => 'test-enq']);
        $res = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/agents', [
            'prenom' => 'TEST_Prenom', 'nom' => 'TEST_Nom', 'email' => 'test_force_pwd@test.local', 'telephone' => '66000000',
            'fonction_id' => $fonction->id, 'sexe' => 'M', 'matricule' => 'TEST-MAT-FPWD',
        ])->assertOk();
        preg_match('/: ([A-Za-z0-9]{14})$/', $res->json('message'), $m);
        $this->resetAuth();

        return [User::where('email', 'test_force_pwd@test.local')->firstOrFail(), $m[1], $admin];
    }

    private function login(string $email, string $password): string
    {
        $this->resetAuth();

        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password])->assertOk()->json('data.token');
    }

    public function test_agent_cree_doit_changer_son_mot_de_passe_avant_toute_autre_action(): void
    {
        [$user, $initial] = $this->agentCreeParAdmin();
        $this->assertTrue($user->must_change_password);

        $h = ['Authorization' => 'Bearer '.$this->login($user->email, $initial)];

        foreach ([['GET', '/api/v1/references'], ['POST', '/api/v1/sync'], ['GET', '/api/v1/assignments'], ['POST', '/api/v1/tax-payments/sync']] as [$verb, $uri]) {
            $this->resetAuth();
            $this->json($verb, $uri, [], $h)->assertStatus(403)
                ->assertJsonPath('code', 'password_change_required')
                ->assertJsonPath('success', false)
                ->assertJsonStructure(['success', 'status', 'message', 'errors', 'code', 'requestId']);
        }

        $this->resetAuth();
        $this->getJson('/api/v1/auth/profile', $h)->assertOk();

        // Même mot de passe : refusé comme changement (drapeau conservé).
        $this->resetAuth();
        $this->postJson('/api/v1/auth/profile', ['email' => $user->email, 'password' => $initial, 'password_confirmation' => $initial], $h)->assertOk();
        $this->assertTrue($user->fresh()->must_change_password);

        $this->resetAuth();
        $this->postJson('/api/v1/auth/profile', ['email' => $user->email, 'password' => 'TEST_Nouveau123', 'password_confirmation' => 'TEST_Nouveau123'], $h)->assertOk();
        $this->assertFalse($user->fresh()->must_change_password);

        $this->resetAuth();
        $this->getJson('/api/v1/references', $h)->assertOk();
    }

    public function test_logout_autorise_avec_drapeau(): void
    {
        [$user, $initial] = $this->agentCreeParAdmin();
        $h = ['Authorization' => 'Bearer '.$this->login($user->email, $initial)];

        $this->postJson('/api/v1/auth/logout', [], $h)->assertOk();
    }

    public function test_reinitialisation_par_un_admin_pose_le_drapeau(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $agent = $this->makeUser('ROLE_ENQUETEUR');
        $this->assertFalse((bool) $agent->must_change_password);

        $payload = fn (User $u) => [
            'email' => $u->email, 'status' => 'active', 'is_active' => true, 'password' => 'TEST_Reset1234',
            'roles' => $u->roles()->pluck('roles.id')->all(),
        ];

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/users/{$agent->id}", $payload($agent))->assertOk();
        $this->assertTrue($agent->fresh()->must_change_password);

        // Sans changement de mot de passe, la modification ne pose pas le drapeau.
        $sansMdp = $this->makeUser('ROLE_ENQUETEUR');
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/users/{$sansMdp->id}", array_diff_key($payload($sansMdp), ['password' => 1]))->assertOk();
        $this->assertFalse((bool) $sansMdp->fresh()->must_change_password);
    }

    public function test_creation_utilisateur_par_un_admin_pose_le_drapeau(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/users', [
            'email' => 'test_new_user@test.local', 'status' => 'active', 'is_active' => true, 'password' => 'TEST_Initial123',
            'roles' => [$this->role('ROLE_ENQUETEUR')->id],
        ])->assertOk();

        $this->assertTrue(User::where('email', 'test_new_user@test.local')->first()->must_change_password);
    }

    public function test_compte_sans_drapeau_non_affecte(): void
    {
        $user = $this->makeUser('ROLE_ENQUETEUR');
        $this->actingAs($user, 'sanctum')->getJson('/api/v1/references')->assertOk();
    }
}
