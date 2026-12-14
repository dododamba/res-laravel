<?php

namespace Tests\Feature\Security;

use App\Models\Parameters\Fonction;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-011 — garde hiérarchique : un ROLE_ADMIN ne peut ni devenir super-admin, ni toucher un super-admin.
 */
class PrivilegeEscalationTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private User $admin;

    private User $super;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser('ROLE_ADMIN');
        $this->super = $this->makeUser('ROLE_SUPER_ADMIN');
        $this->h = ['Authorization' => 'Bearer '.$this->tokenFor($this->admin)];
    }

    private function userPayload(User $u, array $roles, array $extra = []): array
    {
        return array_merge([
            'email' => $u->email, 'firstname' => $u->firstname, 'lastname' => $u->lastname,
            'status' => 'active', 'is_active' => true, 'roles' => $roles,
        ], $extra);
    }

    public function test_un_admin_ne_peut_pas_s_attribuer_le_role_super_admin(): void
    {
        $roles = [$this->role('ROLE_ADMIN')->id, $this->role('ROLE_SUPER_ADMIN')->id];

        $this->putJson("/api/v1/admin/users/{$this->admin->id}", $this->userPayload($this->admin, $roles), $this->h)
            ->assertStatus(403)->assertJsonPath('code', 'forbidden');

        $this->assertFalse($this->admin->roles()->where('slug', 'ROLE_SUPER_ADMIN')->exists());
    }

    public function test_un_admin_ne_peut_pas_creer_un_super_admin(): void
    {
        $this->postJson('/api/v1/admin/users', [
            'email' => 'test_complice@test.local', 'status' => 'active', 'is_active' => true,
            'password' => 'TEST_password123', 'roles' => [$this->role('ROLE_SUPER_ADMIN')->id],
        ], $this->h)->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'test_complice@test.local']);
    }

    public function test_un_admin_ne_peut_pas_modifier_le_mot_de_passe_ni_archiver_un_super_admin(): void
    {
        $payload = $this->userPayload($this->super, [$this->role('ROLE_SUPER_ADMIN')->id], ['password' => 'TEST_pirate123']);

        $this->putJson("/api/v1/admin/users/{$this->super->id}", $payload, $this->h)->assertStatus(403);
        $this->assertTrue(Hash::check('TEST_password123', $this->super->fresh()->password));

        $this->deleteJson("/api/v1/admin/users/{$this->super->id}", [], $this->h)->assertStatus(403);
        $this->assertNotSoftDeleted('users', ['id' => $this->super->id]);
    }

    public function test_un_admin_ne_peut_pas_modifier_les_permissions_d_un_super_admin_ni_les_siennes(): void
    {
        $perm = Permission::create(['id' => (string) Str::uuid(), 'name' => 'ROLE_MANAGE']);

        $this->putJson("/api/v1/admin/users/{$this->super->id}/permissions", ['overrides' => [$perm->id => 'revoke']], $this->h)
            ->assertStatus(403);
        $this->putJson("/api/v1/admin/users/{$this->admin->id}/permissions", ['overrides' => [$perm->id => 'grant']], $this->h)
            ->assertStatus(403);

        $this->assertDatabaseCount('user_permissions', 0);
    }

    public function test_un_admin_ne_peut_pas_accorder_une_permission_qu_il_ne_detient_pas(): void
    {
        $held = Permission::create(['id' => (string) Str::uuid(), 'name' => 'USER_MANAGE']);
        $notHeld = Permission::create(['id' => (string) Str::uuid(), 'name' => 'ROLE_MANAGE']);
        $this->role('ROLE_ADMIN')->permissions()->attach($held->id);
        $agent = $this->makeUser('ROLE_ENQUETEUR');

        $this->putJson("/api/v1/admin/users/{$agent->id}/permissions", ['overrides' => [$notHeld->id => 'grant']], $this->h)
            ->assertStatus(403);
        $this->putJson("/api/v1/admin/users/{$agent->id}/permissions", ['overrides' => [$held->id => 'grant']], $this->h)
            ->assertOk();
    }

    public function test_un_admin_ne_peut_pas_creer_un_agent_de_fonction_super_admin(): void
    {
        $fonction = Fonction::create(['id' => (string) Str::uuid(), 'nom' => 'TEST_SA', 'code' => 'SUPER_ADMIN', 'slug' => 'test-sa']);

        $this->postJson('/api/v1/admin/agents', [
            'prenom' => 'TEST_P', 'nom' => 'TEST_N', 'email' => 'test_agent_sa@test.local', 'telephone' => '000',
            'fonction_id' => $fonction->id, 'sexe' => 'M', 'matricule' => 'TEST_SA_1',
        ], $this->h)->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'test_agent_sa@test.local']);
    }

    public function test_un_admin_peut_toujours_modifier_son_profil_sans_changer_ses_roles(): void
    {
        $payload = $this->userPayload($this->admin, [$this->role('ROLE_ADMIN')->id], ['firstname' => 'TEST_Renamed']);

        $this->putJson("/api/v1/admin/users/{$this->admin->id}", $payload, $this->h)->assertOk();
        $this->assertSame('TEST_Renamed', $this->admin->fresh()->firstname);
    }

    public function test_un_super_admin_peut_attribuer_le_role_super_admin(): void
    {
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($this->super)];
        $roles = [$this->role('ROLE_SUPER_ADMIN')->id];

        $this->putJson("/api/v1/admin/users/{$this->admin->id}", $this->userPayload($this->admin, $roles), $h)->assertOk();
        $this->assertTrue($this->admin->roles()->where('slug', 'ROLE_SUPER_ADMIN')->exists());
    }
}
