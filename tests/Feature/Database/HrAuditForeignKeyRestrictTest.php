<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * [DB-003] Supprimer physiquement une fonction, une personne, un agent, une
 * campagne ou une fiche ne doit plus effacer en cascade agents, affectations,
 * équipes ni historiques. Données de test préfixées TEST_.
 */
class HrAuditForeignKeyRestrictTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_14_000002_restrict_delete_on_hr_and_audit_foreign_keys.php';

    private const CYCLE_CONNECTION = 'db_cycle_hr_test';

    private const TABLES = ['personnes', 'fonctions', 'agents', 'campagnes', 'equipes', 'affectations',
        'recensements', 'maisons', 'operateurs', 'historique_recensements', 'historique_maisons', 'historique_operateurs'];

    private const FOREIGN_KEYS = [
        ['agents', 'personne_id'], ['agents', 'fonction_id'], ['equipes', 'chef_id'],
        ['equipes', 'campagne_id'], ['affectations', 'agent_id'], ['affectations', 'fonction_id'],
        ['historique_recensements', 'recensement_id'], ['historique_maisons', 'maison_id'],
        ['historique_operateurs', 'operateur_id'],
    ];

    /** @return array<string,string> */
    private function seedChain(string $connection): array
    {
        $db = DB::connection($connection);
        $now = now();
        $uuid = fn () => (string) Str::uuid();
        $ids = [
            'personne' => $uuid(), 'fonction' => $uuid(), 'agent' => $uuid(), 'campagne' => $uuid(),
            'recensement' => $uuid(), 'maison' => $uuid(), 'operateur' => $uuid(),
        ];
        $ts = ['created_at' => $now, 'updated_at' => $now];

        $db->table('personnes')->insert(['id' => $ids['personne'], 'prenom' => 'TEST_Prenom', 'nom' => 'TEST_Nom', 'email' => 'test_'.Str::random(6).'@example.test'] + $ts);
        $db->table('fonctions')->insert(['id' => $ids['fonction'], 'uuid' => $ids['fonction'], 'nom' => 'TEST_Fonction', 'slug' => 'test-fonction-'.Str::random(6)] + $ts);
        $db->table('agents')->insert(['id' => $ids['agent'], 'personne_id' => $ids['personne'], 'fonction_id' => $ids['fonction'], 'matricule' => 'TEST_'.Str::random(6)] + $ts);
        $db->table('campagnes')->insert(['id' => $ids['campagne'], 'uuid' => $ids['campagne'], 'nom' => 'TEST_Campagne', 'slug' => 'test-campagne-'.Str::random(6)] + $ts);
        $db->table('equipes')->insert(['id' => $uuid(), 'nom' => 'TEST_Equipe', 'chef_id' => $ids['agent'], 'campagne_id' => $ids['campagne']] + $ts);
        $db->table('affectations')->insert(['id' => $uuid(), 'agent_id' => $ids['agent'], 'fonction_id' => $ids['fonction'], 'date_debut' => $now] + $ts);
        $db->table('recensements')->insert(['id' => $ids['recensement'], 'uuid' => $ids['recensement']] + $ts);
        $db->table('maisons')->insert(['id' => $ids['maison']] + $ts);
        $db->table('operateurs')->insert(['id' => $ids['operateur'], 'uuid' => $ids['operateur'], 'nom_commercial' => 'TEST_Operateur'] + $ts);
        $db->table('historique_recensements')->insert(['id' => $uuid(), 'recensement_id' => $ids['recensement'], 'action' => 'TEST_creation'] + $ts);
        $db->table('historique_maisons')->insert(['id' => $uuid(), 'maison_id' => $ids['maison'], 'action' => 'TEST_creation'] + $ts);
        $db->table('historique_operateurs')->insert(['id' => $uuid(), 'operateur_id' => $ids['operateur'], 'action' => 'TEST_creation'] + $ts);

        return $ids;
    }

    private function counts(string $connection): array
    {
        return collect(self::TABLES)->mapWithKeys(fn ($t) => [$t => DB::connection($connection)->table($t)->count()])->all();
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

    public function test_suppressions_physiques_rh_et_fiches_sont_refusees(): void
    {
        $c = DB::getDefaultConnection();
        $ids = $this->seedChain($c);
        $before = $this->counts($c);

        $this->assertDeleteRefused($c, 'fonctions', $ids['fonction']);
        $this->assertDeleteRefused($c, 'personnes', $ids['personne']);
        $this->assertDeleteRefused($c, 'agents', $ids['agent']);
        $this->assertDeleteRefused($c, 'campagnes', $ids['campagne']);
        $this->assertDeleteRefused($c, 'recensements', $ids['recensement']);
        $this->assertDeleteRefused($c, 'maisons', $ids['maison']);
        $this->assertDeleteRefused($c, 'operateurs', $ids['operateur']);

        $this->assertSame($before, $this->counts($c), 'Aucun agent, affectation, équipe ou historique ne doit avoir disparu.');
    }

    public function test_cycle_migrate_rollback_migrate_conserve_les_donnees(): void
    {
        config(['database.connections.'.self::CYCLE_CONNECTION => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $c = self::CYCLE_CONNECTION;

        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $ids = $this->seedChain($c);
        $before = $this->counts($c);

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        foreach (self::FOREIGN_KEYS as [$table, $column]) {
            $this->assertSame('cascade', $this->onDeleteOf($c, $table, $column), "down {$table}.{$column}");
        }
        $this->assertSame($before, $this->counts($c));

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        foreach (self::FOREIGN_KEYS as [$table, $column]) {
            $this->assertSame('restrict', $this->onDeleteOf($c, $table, $column), "up {$table}.{$column}");
        }
        $this->assertSame($before, $this->counts($c));
        $this->assertDeleteRefused($c, 'fonctions', $ids['fonction']);
        $this->assertSame($before, $this->counts($c));

        DB::purge($c);
    }
}
