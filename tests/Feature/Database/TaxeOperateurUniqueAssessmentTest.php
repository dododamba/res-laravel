<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\TestCase;

/**
 * [DB-023] Index unique taxe_operateurs(operateur_id, taxe_id, annee_fiscale) :
 * présent, doublon refusé (y compris face à une créance supprimée logiquement),
 * migration refusée sans rien modifier si des doublons préexistent, cycle
 * migrate → rollback → migrate sans perte (et sans erreur 1553 sous MySQL/MariaDB).
 * SQLite en mémoire par défaut ; MariaDB jetable si DB_CYCLE_MYSQL_PORT est défini.
 * Données de test préfixées TEST_.
 */
class TaxeOperateurUniqueAssessmentTest extends TestCase
{
    use IsolatedCycleConnection, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_14_000011_add_unique_assessment_index_to_taxe_operateurs_table.php';

    private const INDEX = 'taxe_operateurs_operateur_id_taxe_id_annee_fiscale_unique';

    /** @return array{operateur: string, taxe: string, taxe2: string} */
    private function seedParents(string $c): array
    {
        $now = now();
        $ids = ['operateur' => (string) Str::uuid(), 'taxe' => (string) Str::uuid(), 'taxe2' => (string) Str::uuid()];
        $db = DB::connection($c);
        $db->table('operateurs')->insert(['id' => $ids['operateur'], 'uuid' => $ids['operateur'],
            'nom_commercial' => 'TEST_Operateur_DB023', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['taxe', 'taxe2'] as $key) {
            $db->table('taxes')->insert(['id' => $ids[$key], 'uuid' => $ids[$key], 'code' => 'TEST_DB023_'.Str::random(6),
                'nom' => 'TEST_Taxe_DB023', 'montant' => 1000, 'created_at' => $now, 'updated_at' => $now]);
        }

        return $ids;
    }

    private function insertCreance(string $c, string $operateur, string $taxe, int $annee, bool $deleted = false): string
    {
        $id = (string) Str::uuid();
        DB::connection($c)->table('taxe_operateurs')->insert([
            'id' => $id, 'uuid' => $id, 'operateur_id' => $operateur, 'taxe_id' => $taxe,
            'annee_fiscale' => $annee, 'montant_attendu' => 1000, 'montant_paye' => 0, 'reste_a_payer' => 1000,
            'date_limite' => $annee.'-12-31', 'deleted_at' => $deleted ? now() : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function uniqueIndex(string $c): ?array
    {
        return collect(Schema::connection($c)->getIndexes('taxe_operateurs'))->firstWhere('name', self::INDEX);
    }

    private function fkServedByIndex(string $c, string $column): bool
    {
        foreach (Schema::connection($c)->getIndexes('taxe_operateurs') as $index) {
            if (($index['columns'][0] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    public function test_index_unique_present_et_doublon_refuse(): void
    {
        $c = DB::getDefaultConnection();
        $index = $this->uniqueIndex($c);
        $this->assertNotNull($index, 'index DB-023 présent');
        $this->assertTrue($index['unique']);
        $this->assertSame(['operateur_id', 'taxe_id', 'annee_fiscale'], $index['columns']);

        $ids = $this->seedParents($c);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026);
        // Autre exercice, autre taxe : autorisés.
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2027);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe2'], 2026);

        try {
            $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026);
            $this->fail('Une seconde créance (opérateur, taxe, exercice) aurait dû être refusée.');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }

        $this->assertSame(3, DB::table('taxe_operateurs')->where('operateur_id', $ids['operateur'])->count());
    }

    public function test_creance_supprimee_logiquement_bloque_la_recreation(): void
    {
        // Comportement voulu à ce jour (AnnualTaxAssessmentService, DEC-051 b en attente) :
        // une créance supprimée logiquement n'est pas recréée pour le même exercice.
        $c = DB::getDefaultConnection();
        $ids = $this->seedParents($c);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026, deleted: true);

        $this->expectException(QueryException::class);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026);
    }

    public function test_migration_refusee_si_doublons_preexistants_sans_modifier_les_donnees(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db023_refus');
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertNull($this->uniqueIndex($c));

        $ids = $this->seedParents($c);
        // Groupe 1 : deux créances actives. Groupe 2 : une supprimée logiquement + une active.
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe2'], 2026, deleted: true);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe2'], 2026);
        // Sans doublon.
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2027);
        $before = DB::connection($c)->table('taxe_operateurs')->orderBy('id')->get()->toArray();

        try {
            $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true]);
            $this->fail('La migration aurait dû être refusée.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('[DB-023]', $e->getMessage());
            $this->assertStringContainsString('2 groupe(s)', $e->getMessage());
            $this->assertStringContainsString('4 ligne(s)', $e->getMessage());
            $this->assertStringContainsString('1 groupe(s) avec plusieurs créances actives', $e->getMessage());
            $this->assertStringContainsString('1 groupe(s) impliquant une créance supprimée', $e->getMessage());
        }

        $this->assertNull($this->uniqueIndex($c), 'index non créé');
        $this->assertEquals($before, DB::connection($c)->table('taxe_operateurs')->orderBy('id')->get()->toArray(), 'aucune ligne modifiée');
        $this->assertFalse(DB::connection($c)->table('migrations')->where('migration', 'like', '%000011_add_unique_assessment%')->exists());

        DB::purge($c);
    }

    public function test_cycle_migrate_rollback_migrate_deux_fois(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db023');
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertNotNull($this->uniqueIndex($c));

        $ids = $this->seedParents($c);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe'], 2026);
        $this->insertCreance($c, $ids['operateur'], $ids['taxe2'], 2026, deleted: true);
        $before = DB::connection($c)->table('taxe_operateurs')->orderBy('id')->get()->toArray();

        for ($i = 1; $i <= 2; $i++) {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
            $this->assertNull($this->uniqueIndex($c), "cycle {$i} : index supprimé");
            $fkColumns = collect(Schema::connection($c)->getForeignKeys('taxe_operateurs'))->pluck('columns')->all();
            $this->assertContains(['operateur_id'], $fkColumns, "cycle {$i} : FK operateur_id conservée");
            $this->assertContains(['taxe_id'], $fkColumns, "cycle {$i} : FK taxe_id conservée");
            if ($this->cycleDriver() !== 'sqlite') {
                // InnoDB exige un index servant la FK (sinon erreur 1553 au DROP).
                $this->assertTrue($this->fkServedByIndex($c, 'operateur_id'), "cycle {$i} : FK operateur_id servie par un index");
            }
            $this->assertEquals($before, DB::connection($c)->table('taxe_operateurs')->orderBy('id')->get()->toArray());

            $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
            $this->assertNotNull($this->uniqueIndex($c), "cycle {$i} : index recréé");
            $this->assertEquals($before, DB::connection($c)->table('taxe_operateurs')->orderBy('id')->get()->toArray());
        }

        DB::purge($c);
    }
}
