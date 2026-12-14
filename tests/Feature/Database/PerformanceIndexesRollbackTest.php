<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\TestCase;

/**
 * [DB-022] Le retour arrière de la migration d'index (DB-009) doit réussir aussi sous
 * MySQL/MariaDB, où InnoDB s'appuie sur l'index composite affectations(agent_id, statut)
 * pour la clé étrangère affectations.agent_id (erreur 1553 avant correction).
 * Après le retour arrière, la clé étrangère est toujours présente et servie par un index.
 *
 * SQLite en mémoire par défaut ; MariaDB jetable si DB_CYCLE_MYSQL_PORT est défini.
 */
class PerformanceIndexesRollbackTest extends TestCase
{
    use IsolatedCycleConnection;

    private const MIGRATION = 'database/migrations/2026_12_14_000003_add_performance_indexes.php';

    private function agentIdIsServedByAnIndex(string $c): bool
    {
        foreach (Schema::connection($c)->getIndexes('affectations') as $index) {
            if (($index['columns'][0] ?? null) === 'agent_id') {
                return true;
            }
        }

        return false;
    }

    private function hasAgentForeignKey(string $c): bool
    {
        foreach (Schema::connection($c)->getForeignKeys('affectations') as $fk) {
            if ($fk['columns'] === ['agent_id']) {
                return true;
            }
        }

        return false;
    }

    public function test_cycle_complet_deux_fois_avec_cle_etrangere_conservee(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db022');
        $schema = Schema::connection($c);

        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertTrue($schema->hasIndex('affectations', 'affectations_agent_id_statut_index'));

        // Deux cycles complets : le second part de l'état laissé par le premier.
        for ($i = 1; $i <= 2; $i++) {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
            $this->assertFalse($schema->hasIndex('affectations', 'affectations_agent_id_statut_index'), "cycle {$i} : composite supprimé");
            $this->assertTrue($this->hasAgentForeignKey($c), "cycle {$i} : FK agent_id conservée");
            if ($this->cycleDriver() !== 'sqlite') {
                // SQLite n'exige pas d'index pour une FK ; InnoDB oui.
                $this->assertTrue($this->agentIdIsServedByAnIndex($c), "cycle {$i} : FK servie par un index");
            }

            $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
            $this->assertTrue($schema->hasIndex('affectations', 'affectations_agent_id_statut_index'), "cycle {$i} : composite recréé");
            $this->assertTrue($this->hasAgentForeignKey($c));
        }

        DB::purge($c);
    }
}
