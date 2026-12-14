<?php

namespace Tests\Feature\Backend;

use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
    /**
     * QA-003 : SQLite accepte un identifiant inexistant entre guillemets doubles (il le traite
     * comme une chaîne littérale) : `where "colonne_absente" like ?` ne lève PAS d'erreur et
     * renvoie simplement 0 ligne. Les tests fonctionnels ci-dessus ne détectent donc pas, à eux
     * seuls, une colonne fantôme ajoutée à côté de colonnes réelles. Ce test capture le SQL réel
     * de la recherche (tous les types, avec terme) et vérifie que chaque identifiant entre
     * guillemets est soit une table référencée par la requête, soit une colonne existante de
     * l'une de ces tables (Schema::getColumnListing).
     */
    public function test_chaque_identifiant_sql_de_la_recherche_existe_dans_le_schema(): void
    {
        $admin = $this->makeUser('ROLE_ADMIN');
        $this->menage(['chef_nom' => 'TEST_Schema', 'chef_telephone' => '66000000']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach (['menage', 'habitat', 'operateur', 'all'] as $type) {
            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/search?type='.$type.'&q=TEST_Schema')
                ->assertOk();
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $searchQueries = array_values(array_filter(
            $queries,
            fn (array $q) => preg_match('/from [`"](recensements|maisons|operateurs)[`"]/', $q['query']) === 1
                && str_contains($q['query'], ' like ')
        ));
        $this->assertNotEmpty($searchQueries, 'Aucune requête de recherche capturée.');
        $tablesSeen = [];

        foreach ($searchQueries as $q) {
            $sql = $q['query'];
            preg_match_all('/(?:from|join)\s+[`"]([a-z0-9_]+)[`"]/i', $sql, $m);
            $tables = array_unique($m[1]);
            $tablesSeen = array_merge($tablesSeen, $tables);

            $allowed = $tables;
            foreach ($tables as $table) {
                $this->assertTrue(Schema::hasTable($table), "Table inexistante dans la requête : {$table}");
                $allowed = array_merge($allowed, Schema::getColumnListing($table));
            }

            // Identifiants entre guillemets doubles (SQLite) ou accents graves (MySQL/MariaDB).
            preg_match_all('/[`"]([a-z0-9_]+)[`"]/i', $sql, $ids);
            foreach (array_unique($ids[1]) as $identifier) {
                $this->assertContains(
                    $identifier,
                    $allowed,
                    "Identifiant SQL inconnu « {$identifier} » (colonne inexistante ?) dans : {$sql}"
                );
            }
        }

        // Les trois familles de recherche ont bien été contrôlées.
        foreach (['recensements', 'maisons', 'operateurs'] as $table) {
            $this->assertContains($table, $tablesSeen, "Requête de recherche sur {$table} non capturée.");
        }
    }
}
