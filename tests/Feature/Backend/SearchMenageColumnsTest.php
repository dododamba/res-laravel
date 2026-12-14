<?php

namespace Tests\Feature\Backend;

use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Security\Concerns\CreatesSecurityActors;
use Tests\TestCase;

/**
 * DB-006 : la recherche de ménages filtrait sur des colonnes inexistantes
 * (chef_menage_nom, chef_menage_telephone, telephone_chef, numero_fiche) → erreur SQL.
 */
class SearchMenageColumnsTest extends TestCase
{
    use CreatesSecurityActors;
    use RefreshDatabase;

    private function menage(array $attributes): Recensement
    {
        return Recensement::create(array_merge([
            'id' => (string) Str::uuid(),
            'uuid' => (string) Str::uuid(),
        ], $attributes));
    }

    public function test_recherche_menage_par_nom_du_chef_renvoie_la_fiche(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $cible = $this->menage(['chef_nom' => 'TEST_Mahamat', 'chef_prenom' => 'TEST_Ali', 'chef_telephone' => '66001122']);
        $this->menage(['chef_nom' => 'TEST_Autre', 'chef_telephone' => '99887766']);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/search?type=menage&q=TEST_Mahamat');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $cible->id)
            ->assertJsonPath('data.0.type', 'menage')
            ->assertJsonPath('data.0.telephone', '66001122');
    }

    public function test_recherche_menage_par_telephone_et_adresse(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $cible = $this->menage(['chef_nom' => 'TEST_Fatime', 'chef_telephone' => '66554433', 'adresse' => 'TEST_Rue des Palmiers']);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/search?type=menage&q=66554433')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $cible->id);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/search?type=menage&q=Palmiers')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $cible->id);
    }

    public function test_recherche_globale_avec_terme_ne_provoque_pas_d_erreur(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $this->menage(['chef_nom' => 'TEST_Global']);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/search?q=TEST_Global')
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('meta.total', 1);
    }
}
