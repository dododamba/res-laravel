<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * [DB-009] Les index de performance existent après migration, disparaissent
 * au retour arrière de leur seule migration et reviennent à la ré-application.
 * Exécuté sur une base SQLite en mémoire isolée.
 */
class PerformanceIndexesTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_14_000003_add_performance_indexes.php';

    private const CONNECTION = 'db_cycle_index_test';

    private const EXPECTED = [
        'recensements' => ['recensements_statut_deleted_at_index', 'recensements_updated_at_index'],
        'maisons' => ['maisons_statut_deleted_at_index', 'maisons_updated_at_index'],
        'operateurs' => ['operateurs_statut_deleted_at_index', 'operateurs_updated_at_index', 'operateurs_nom_commercial_index'],
        'taxe_operateurs' => ['taxe_operateurs_statut_deleted_at_index', 'taxe_operateurs_annee_fiscale_statut_index', 'taxe_operateurs_date_limite_index'],
        'paiement_taxes' => ['paiement_taxes_statut_deleted_at_index', 'paiement_taxes_date_paiement_index'],
        'audit_logs' => ['audit_logs_object_class_object_id_index', 'audit_logs_created_at_index'],
        'affectations' => ['affectations_agent_id_statut_index'],
    ];

    private function assertIndexes(bool $present): void
    {
        $schema = Schema::connection(self::CONNECTION);
        foreach (self::EXPECTED as $table => $names) {
            foreach ($names as $name) {
                $this->assertSame($present, $schema->hasIndex($table, $name), "{$table}.{$name}");
            }
        }
    }

    public function test_cycle_migrate_rollback_migrate_des_index(): void
    {
        config(['database.connections.'.self::CONNECTION => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $c = self::CONNECTION;

        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertIndexes(true);

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertIndexes(false);

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertIndexes(true);

        DB::purge($c);
    }
}
