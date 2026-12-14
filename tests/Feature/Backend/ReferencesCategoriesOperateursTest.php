<?php

namespace Tests\Feature\Backend;

use App\Models\Operateur;
use App\Models\Parameters\CategorieOperateur;
use App\Models\Parameters\Secteur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Sync\Concerns\SyncFixtures;
use Tests\TestCase;

/**
 * API-009 : GET /references expose `parametres.categories_operateurs` (secteur d'activité d'un
 * opérateur, envoyé par le mobile en `categorie_id`). Ajout non cassant ; seules les catégories
 * actives sont listées ; l'id exposé est celui que /sync accepte pour `categorie_id`.
 */
class ReferencesCategoriesOperateursTest extends TestCase
{
    use RefreshDatabase, SyncFixtures;

    private CategorieOperateur $active;

    private CategorieOperateur $inactive;

    private Secteur $secteur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSyncFixtures();

        $this->active = CategorieOperateur::create(['nom' => 'TEST_Commerce', 'code' => 'TEST-COM', 'couleur' => '#112233', 'icone' => 'shop', 'ordre_affichage' => 1]);
        $this->inactive = CategorieOperateur::create(['nom' => 'TEST_Inactive', 'code' => 'TEST-INA', 'is_active' => false]);
        $this->secteur = Secteur::create(['nom' => 'TEST_Secteur', 'code' => 'TEST-SEC', 'carre_id' => $this->c->id]);
    }

    private function references(): array
    {
        $this->resetAuth();

        return $this->actingAs($this->agentUser, 'sanctum')->getJson('/api/v1/references')
            ->assertOk()->json('data');
    }

    public function test_cle_presente_forme_des_elements_et_cles_existantes_conservees(): void
    {
        $data = $this->references();

        $this->assertArrayHasKey('categories_operateurs', $data['parametres']);
        // Ajout non cassant : les clés existantes sont toujours là.
        foreach (['besoins_prioritaires', 'fonctions_agents', 'usages_principaux', 'types_construction', 'statuts_fonciers',
            'sources_eau', 'sources_energie', 'assainissements', 'gestion_dechets'] as $key) {
            $this->assertArrayHasKey($key, $data['parametres']);
        }
        foreach (['quartiers', 'carres', 'secteurs', 'avenues'] as $key) {
            $this->assertArrayHasKey($key, $data['geographie']);
        }
        $this->assertArrayHasKey('campagnes', $data);

        $items = $data['parametres']['categories_operateurs'];
        $this->assertCount(1, $items);
        $this->assertSame(['id', 'nom', 'code', 'slug', 'couleur', 'icone'], array_keys($items[0]));
        $this->assertSame($this->active->id, $items[0]['id']);
        $this->assertSame('TEST_Commerce', $items[0]['nom']);
        $this->assertSame('TEST-COM', $items[0]['code']);
        $this->assertSame('#112233', $items[0]['couleur']);
        $this->assertSame('shop', $items[0]['icone']);
    }

    public function test_categorie_inactive_ou_supprimee_non_exposee(): void
    {
        $deleted = CategorieOperateur::create(['nom' => 'TEST_Supprimee', 'code' => 'TEST-DEL']);
        $deleted->delete();

        $ids = array_column($this->references()['parametres']['categories_operateurs'], 'id');

        $this->assertNotContains($this->inactive->id, $ids);
        $this->assertNotContains($deleted->id, $ids);
    }

    public function test_sync_operateur_avec_categorie_issue_de_references_accepte(): void
    {
        $data = $this->references();
        $categorieId = $data['parametres']['categories_operateurs'][0]['id'];
        $secteurId = collect($data['geographie']['secteurs'])->firstWhere('id', $this->secteur->id)['id'];

        $op = $this->operateurPayload(['categorie_id' => $categorieId, 'secteur_id' => $secteurId, 'effectif' => 4]);
        $res = $this->syncPush($this->agentUser, ['menages' => [], 'habitats' => [], 'operateurs' => [$op]])->assertOk();

        $r = $this->resultFor($res, $op['uuid']);
        $this->assertSame('accepted', $r['status'], json_encode($r));
        $this->assertNotContains('categorie_id', $r['missing_fields']);
        $this->assertSame($categorieId, Operateur::withoutGlobalScopes()->find($op['uuid'])->categorie_id);
    }

    public function test_negatif_libelle_au_lieu_de_l_id_rejete(): void
    {
        $op = $this->operateurPayload(['categorie_id' => 'TEST_Commerce', 'secteur_id' => $this->secteur->id, 'effectif' => 4]);
        $res = $this->syncPush($this->agentUser, ['menages' => [], 'habitats' => [], 'operateurs' => [$op]])->assertOk();

        $r = $this->resultFor($res, $op['uuid']);
        $this->assertNotSame('accepted', $r['status']);
        $this->assertArrayHasKey('categorie_id', $r['errors'] ?? []);
    }

    public function test_negatif_sans_categorie_fiche_incomplete(): void
    {
        $op = $this->operateurPayload(['secteur_id' => $this->secteur->id, 'effectif' => 4]);
        $res = $this->syncPush($this->agentUser, ['menages' => [], 'habitats' => [], 'operateurs' => [$op]])->assertOk();

        $r = $this->resultFor($res, $op['uuid']);
        $this->assertSame('incomplete', $r['status']);
        $this->assertSame(['categorie_id'], $r['missing_fields']);
    }
}
