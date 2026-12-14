<?php

namespace Tests\Feature\Security;

use App\Models\Exoneration;
use App\Models\Taxe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * SEC-003 / API-011 — catalogue fiscal, exonérations, recouvrements et routes legacy
 * réservés aux administrateurs.
 */
class FiscalCatalogAuthorizationTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private function makeTaxe(): Taxe
    {
        $id = (string) Str::uuid();

        return Taxe::create([
            'id' => $id, 'uuid' => $id, 'code' => 'TEST_TX_'.Str::random(4),
            'nom' => 'TEST_Taxe', 'categorie' => 'TEST', 'montant' => 1000,
            'mode_calcul' => 'fixe', 'periodicite' => 'annuelle', 'actif' => true,
        ]);
    }

    public static function fieldRoles(): array
    {
        return [['ROLE_ENQUETEUR'], ['ROLE_CHEF_CARRE'], ['ROLE_DELEGUE']];
    }

    #[DataProvider('fieldRoles')]
    public function test_un_role_terrain_ne_peut_ni_lire_ni_modifier_le_catalogue_fiscal(string $role): void
    {
        $agent = $this->makeUser($role);
        $taxe = $this->makeTaxe();
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($agent)];

        $this->getJson('/api/v1/taxes', $h)->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->postJson('/api/v1/taxes', [
            'nom' => 'TEST_Pirate', 'code' => 'TEST_PIRATE', 'categorie' => 'X',
            'montant' => 1, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle',
        ], $h)->assertStatus(403);
        $this->putJson("/api/v1/taxes/{$taxe->id}", ['montant' => 0], $h)->assertStatus(403);
        $this->deleteJson("/api/v1/taxes/{$taxe->id}", [], $h)->assertStatus(403);

        $this->assertDatabaseHas('taxes', ['id' => $taxe->id, 'montant' => 1000, 'deleted_at' => null]);
        $this->assertDatabaseMissing('taxes', ['code' => 'TEST_PIRATE']);
    }

    #[DataProvider('fieldRoles')]
    public function test_un_role_terrain_ne_peut_pas_accorder_d_exoneration_ni_de_recouvrement(string $role): void
    {
        $agent = $this->makeUser($role);
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($agent)];

        $this->postJson('/api/v1/exonerations', ['motif' => 'TEST', 'autorite' => 'TEST', 'montant_exonere' => 10], $h)
            ->assertStatus(403);
        $this->getJson('/api/v1/exonerations', $h)->assertStatus(403);
        $this->postJson('/api/v1/recouvrements', [], $h)->assertStatus(403);
        $this->getJson('/api/v1/recouvrements', $h)->assertStatus(403);
        $this->assertDatabaseCount('exonerations', 0);
    }

    public function test_les_18_routes_legacy_sont_refusees_a_un_enqueteur(): void
    {
        $agent = $this->makeUser('ROLE_ENQUETEUR');
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($agent)];
        $x = (string) Str::uuid();

        $legacy = [
            ['POST', '/api/v1/login'], ['POST', '/api/v1/recensements'], ['POST', '/api/v1/maisons'],
            ['POST', '/api/v1/operateurs'], ['POST', '/api/v1/sync/push'], ['GET', '/api/v1/global-stats'],
            ['GET', '/api/v1/dashboard/statistics'], ['GET', '/api/v1/statistics/by-quartier'],
            ['GET', '/api/v1/statistics/carres'], ['GET', '/api/v1/taxes'], ['GET', '/api/v1/paiements'],
            ['POST', '/api/v1/paiements'], ['POST', '/api/v1/paiements/create'],
            ['GET', "/api/v1/operateurs/{$x}/taxes"], ['GET', '/api/v1/dashboard/taxes'],
            ['GET', '/api/v1/statistiques/taxes'], ['GET', '/api/v1/recouvrements'], ['GET', '/api/v1/exonerations'],
        ];

        foreach ($legacy as [$method, $uri]) {
            $this->json($method, $uri, [], $h)->assertStatus(403);
        }
    }

    public function test_un_administrateur_gere_le_catalogue_fiscal(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($admin)];

        $this->postJson('/api/v1/taxes', [
            'nom' => 'TEST_Taxe admin', 'code' => 'TEST_ADM', 'categorie' => 'TEST',
            'montant' => 500, 'mode_calcul' => 'fixe', 'periodicite' => 'annuelle',
        ], $h)->assertStatus(201);
        $this->getJson('/api/v1/taxes', $h)->assertOk();
    }

    public function test_un_role_dont_le_libelle_contient_admin_n_est_pas_administrateur(): void
    {
        // SEC-020 côté API : plus de correspondance floue sur le libellé du rôle.
        $faux = $this->makeUser('ROLE_FAUX');
        $faux->roles()->first()->update(['name' => 'Pseudo ROLE_ADMIN']);
        $h = ['Authorization' => 'Bearer '.$this->tokenFor($faux)];

        $this->getJson('/api/v1/taxes', $h)->assertStatus(403);
        $this->getJson('/api/v1/admin/quartiers', $h)->assertStatus(403);
    }

    public function test_les_policies_refusent_aussi_hors_route_defense_en_profondeur(): void
    {
        $agent = $this->makeUser('ROLE_ENQUETEUR');
        $admin = $this->makeUser('ROLE_ADMIN');

        foreach (['viewAny', 'create', 'update', 'delete'] as $ability) {
            $this->assertTrue(Gate::forUser($agent)->denies($ability, Taxe::class), $ability);
            $this->assertTrue(Gate::forUser($admin)->allows($ability, Taxe::class), $ability);
        }
        $this->assertTrue(Gate::forUser($agent)->denies('create', Exoneration::class));
        $this->assertTrue(Gate::forUser($admin)->allows('create', Exoneration::class));
    }
}
