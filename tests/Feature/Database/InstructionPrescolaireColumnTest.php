<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\Feature\Database\Concerns\SeedsTestSurveyRows;
use Tests\TestCase;

/**
 * [DB-005 / DEC-045 (c) / DEC-047] Compteur dédié recensements.instruction_prescolaire :
 * présent, défaut 0, NULL repris quand l'instruction est inconnue, cycle
 * migrate → rollback → migrate sans perte, retour arrière refusé s'il y a des comptes > 0.
 * Données de test préfixées TEST_.
 */
class InstructionPrescolaireColumnTest extends TestCase
{
    use IsolatedCycleConnection, RefreshDatabase, SeedsTestSurveyRows;

    private const MIGRATION = 'database/migrations/2026_12_14_000010_add_instruction_prescolaire_to_recensements_table.php';

    private function insertMenage(string $connection, array $values = []): string
    {
        $id = (string) Str::uuid();
        DB::connection($connection)->table('recensements')->insert(['id' => $id, 'uuid' => $id, 'chef_nom' => 'TEST_Chef_Prescolaire',
            'statut' => 'valide', 'created_at' => now(), 'updated_at' => now()] + $values);

        return $id;
    }

    private function prescolaire(string $connection, string $id): mixed
    {
        return DB::connection($connection)->table('recensements')->where('id', $id)->value('instruction_prescolaire');
    }

    public function test_colonne_presente_nullable_et_defaut_zero(): void
    {
        $this->assertTrue(Schema::hasColumn('recensements', 'instruction_prescolaire'));

        $column = collect(Schema::getColumns('recensements'))->firstWhere('name', 'instruction_prescolaire');
        $this->assertTrue($column['nullable'], 'NULL = instruction inconnue (DEC-019), comme les compteurs voisins');

        $c = DB::getDefaultConnection();
        $omitted = $this->insertMenage($c);
        $this->assertSame(0, (int) $this->prescolaire($c, $omitted));
        $this->assertNotNull($this->prescolaire($c, $omitted), 'colonne omise → défaut 0');

        $explicit = $this->insertMenage($c, ['instruction_prescolaire' => 3]);
        $this->assertSame(3, (int) $this->prescolaire($c, $explicit));

        $unknown = $this->insertMenage($c, ['instruction_prescolaire' => null]);
        $this->assertNull($this->prescolaire($c, $unknown));
    }

    public function test_cycle_migrate_rollback_migrate_et_reprise(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db005_presco');
        $schema = Schema::connection($c);
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertTrue($schema->hasColumn('recensements', 'instruction_prescolaire'));
        $this->seedTestSurveyRows($c);

        // Instruction connue (4 compteurs à 0 ou plus) et instruction inconnue (un compteur NULL).
        $known = $this->insertMenage($c, ['instruction_aucun' => 1, 'instruction_primaire' => 2, 'instruction_prescolaire' => 0]);
        $unknown = $this->insertMenage($c, ['instruction_primaire' => null, 'instruction_prescolaire' => null]);
        $before = $this->surveyCounts($c);

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertFalse($schema->hasColumn('recensements', 'instruction_prescolaire'));
        $this->assertSame($before, $this->surveyCounts($c));
        $this->assertSame(2, (int) DB::connection($c)->table('recensements')->where('id', $known)->value('instruction_primaire'));

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertTrue($schema->hasColumn('recensements', 'instruction_prescolaire'));
        $this->assertSame($before, $this->surveyCounts($c));
        $this->assertSame(0, (int) $this->prescolaire($c, $known));
        $this->assertNotNull($this->prescolaire($c, $known), 'instruction connue → 0 (aucun préscolaire comptable avant DEC-045)');
        $this->assertNull($this->prescolaire($c, $unknown), 'instruction inconnue → NULL, jamais un 0 inventé');

        DB::purge($c);
    }

    public function test_retour_arriere_refuse_si_comptes_non_nuls(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db005_presco_refus');
        $schema = Schema::connection($c);
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $id = $this->insertMenage($c, ['instruction_prescolaire' => 2]);

        try {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true]);
            $this->fail('Le retour arrière aurait dû être refusé.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('[DB-005]', $e->getMessage());
        }

        $this->assertTrue($schema->hasColumn('recensements', 'instruction_prescolaire'));
        $this->assertSame(2, (int) $this->prescolaire($c, $id));

        DB::purge($c);
    }
}
