<?php

namespace Tests\Feature\Backend;

use App\Models\Parameters\Fonction;
use App\Models\User;
use App\Services\AgentAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-012 : les comptes d'agents étaient créés avec le mot de passe fixe « 12345678 ».
 */
class AgentInitialPasswordTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private function payload(string $suffix): array
    {
        $fonction = Fonction::firstOrCreate(['code' => 'ENQUETEUR'], ['id' => (string) Str::uuid(), 'nom' => 'TEST_Enq', 'slug' => 'test-enq']);

        return [
            'prenom' => 'TEST_Prenom', 'nom' => 'TEST_Nom', 'email' => "test_agent_{$suffix}@test.local",
            'telephone' => '66000000', 'fonction_id' => $fonction->id, 'sexe' => 'M', 'matricule' => 'TEST-MAT-'.$suffix,
        ];
    }

    private function extrairePassword(string $message): string
    {
        $this->assertMatchesRegularExpression('/: ([A-Za-z0-9]{14})$/', $message);
        preg_match('/: ([A-Za-z0-9]{14})$/', $message, $m);

        return $m[1];
    }

    public function test_api_creation_agent_mot_de_passe_aleatoire_communique_une_fois(): void
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        $r1 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/agents', $this->payload('a1'))->assertOk();
        $r2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/agents', $this->payload('a2'))->assertOk();

        $p1 = $this->extrairePassword($r1->json('message'));
        $p2 = $this->extrairePassword($r2->json('message'));
        $this->assertNotSame($p1, $p2);

        $u1 = User::where('email', 'test_agent_a1@test.local')->firstOrFail();
        $this->assertTrue(Hash::check($p1, $u1->password));
        $this->assertFalse(Hash::check('12345678', $u1->password));
        // Le mot de passe n'apparaît pas ailleurs dans la réponse (hash masqué, pas de champ en clair).
        $this->assertSame(1, substr_count($r1->getContent(), $p1));

        // L'agent peut se connecter avec ce mot de passe.
        $this->resetAuth();
        $this->postJson('/api/v1/auth/login', ['email' => 'test_agent_a1@test.local', 'password' => $p1])->assertOk();
    }

    public function test_web_creation_agent_mot_de_passe_dans_le_message_flash(): void
    {
        $admin = $this->makeUser('ROLE_SUPER_ADMIN');

        $response = $this->actingAs($admin)->post('/admin/agent', $this->payload('w1'))->assertRedirect();
        $password = $this->extrairePassword(session('success'));

        $user = User::where('email', 'test_agent_w1@test.local')->firstOrFail();
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertFalse(Hash::check('12345678', $user->password));
    }

    public function test_generation_mot_de_passe(): void
    {
        $service = app(AgentAccountService::class);
        $mots = collect(range(1, 20))->map(fn () => $service->generateInitialPassword());
        $this->assertSame(20, $mots->unique()->count());
        $mots->each(fn ($p) => $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{14}$/', $p));
    }
}
