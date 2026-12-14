<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * [DB-002] Les données financières ne doivent plus disparaître en cascade
 * lors d'une suppression physique d'un opérateur, d'une taxe ou d'une affectation.
 * Données de test préfixées TEST_.
 */
class FiscalForeignKeyRestrictTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_14_000001_restrict_delete_on_fiscal_foreign_keys.php';

    private const CYCLE_CONNECTION = 'db_cycle_test';

    /** @return array<string,string> identifiants créés */
    private function seedFiscalChain(string $connection): array
    {
        $db = DB::connection($connection);
        $now = now();
        $ids = [
            'operateur' => (string) Str::uuid(),
            'taxe' => (string) Str::uuid(),
            'taxe_operateur' => (string) Str::uuid(),
            'paiement' => (string) Str::uuid(),
        ];

        $db->table('operateurs')->insert([
            'id' => $ids['operateur'], 'uuid' => $ids['operateur'],
            'nom_commercial' => 'TEST_Operateur', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('taxes')->insert([
            'id' => $ids['taxe'], 'uuid' => $ids['taxe'],
            'code' => 'TEST_TAXE', 'nom' => 'TEST_Taxe', 'montant' => 1000,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('taxe_operateurs')->insert([
            'id' => $ids['taxe_operateur'], 'uuid' => $ids['taxe_operateur'],
            'operateur_id' => $ids['operateur'], 'taxe_id' => $ids['taxe'],
            'annee_fiscale' => 2026, 'montant_attendu' => 1000, 'montant_paye' => 500,
            'reste_a_payer' => 500, 'date_limite' => '2026-12-31',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('paiement_taxes')->insert([
            'id' => $ids['paiement'], 'uuid' => $ids['paiement'],
            'taxe_operateur_id' => $ids['taxe_operateur'], 'date_paiement' => $now,
            'montant' => 500, 'numero_recu' => 'TEST_RECU_'.Str::random(8),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('exonerations')->insert([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(),
            'taxe_operateur_id' => $ids['taxe_operateur'], 'motif' => 'TEST_motif',
            'autorite' => 'TEST_autorite', 'date_exoneration' => '2026-01-01',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('recouvrements')->insert([
            'id' => (string) Str::uuid(), 'uuid' => (string) Str::uuid(),
            'taxe_operateur_id' => $ids['taxe_operateur'], 'date_relance' => $now,
            'commentaires' => 'TEST_relance', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->table('historique_paiements')->insert([
            'id' => (string) Str::uuid(), 'taxe_operateur_id' => $ids['taxe_operateur'],
            'paiement_id' => $ids['paiement'], 'action' => 'TEST_paiement',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $ids;
    }

    private function fiscalCounts(string $connection): array
    {
        $db = DB::connection($connection);

        return collect(['operateurs', 'taxes', 'taxe_operateurs', 'paiement_taxes', 'exonerations', 'recouvrements', 'historique_paiements'])
            ->mapWithKeys(fn ($t) => [$t => $db->table($t)->count()])
            ->all();
    }

    private function assertDeleteRefused(string $connection, string $table, string $id): void
    {
        try {
            DB::connection($connection)->table($table)->where('id', $id)->delete();
            $this->fail("La suppression physique dans {$table} aurait dû être refusée (ON DELETE RESTRICT).");
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('constraint', $e->getMessage());
        }
    }

    private function onDeleteOf(string $connection, string $table, string $column): ?string
    {
        $fk = collect(Schema::connection($connection)->getForeignKeys($table))
            ->first(fn ($fk) => $fk['columns'] === [$column]);

        return $fk ? strtolower((string) $fk['on_delete']) : null;
    }

    public function test_suppression_physique_operateur_avec_paiement_est_refusee(): void
    {
        $connection = DB::getDefaultConnection();
        $ids = $this->seedFiscalChain($connection);
        $before = $this->fiscalCounts($connection);

        $this->assertDeleteRefused($connection, 'operateurs', $ids['operateur']);
        $this->assertDeleteRefused($connection, 'taxes', $ids['taxe']);
        $this->assertDeleteRefused($connection, 'taxe_operateurs', $ids['taxe_operateur']);
        $this->assertDeleteRefused($connection, 'paiement_taxes', $ids['paiement']);

        $this->assertSame($before, $this->fiscalCounts($connection), 'Aucune donnée financière ne doit avoir disparu.');
        $this->assertDatabaseHas('paiement_taxes', ['id' => $ids['paiement'], 'montant' => 500]);
    }

    public function test_cycle_migrate_rollback_migrate_conserve_les_donnees(): void
    {
        config(['database.connections.'.self::CYCLE_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        $c = self::CYCLE_CONNECTION;

        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertSame('restrict', $this->onDeleteOf($c, 'paiement_taxes', 'taxe_operateur_id'));

        $ids = $this->seedFiscalChain($c);
        $before = $this->fiscalCounts($c);

        // Retour arrière de CETTE migration uniquement : cascade rétablie, données intactes.
        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertSame('cascade', $this->onDeleteOf($c, 'paiement_taxes', 'taxe_operateur_id'));
        $this->assertSame('cascade', $this->onDeleteOf($c, 'taxe_operateurs', 'operateur_id'));
        $this->assertSame($before, $this->fiscalCounts($c));

        // Ré-application : restrict, données toujours intactes.
        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        foreach ([
            ['taxe_operateurs', 'operateur_id'], ['taxe_operateurs', 'taxe_id'],
            ['paiement_taxes', 'taxe_operateur_id'], ['exonerations', 'taxe_operateur_id'],
            ['recouvrements', 'taxe_operateur_id'], ['historique_paiements', 'taxe_operateur_id'],
            ['historique_paiements', 'paiement_id'],
        ] as [$table, $column]) {
            $this->assertSame('restrict', $this->onDeleteOf($c, $table, $column), "{$table}.{$column}");
        }
        $this->assertSame($before, $this->fiscalCounts($c));
        $this->assertDeleteRefused($c, 'operateurs', $ids['operateur']);
        $this->assertSame($before, $this->fiscalCounts($c));

        DB::purge($c);
    }
}
