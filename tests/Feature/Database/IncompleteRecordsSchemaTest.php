<?php

namespace Tests\Feature\Database;

use App\Models\Maison;
use App\Models\Operateur;
use App\Models\Recensement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\Feature\Database\Concerns\SeedsTestSurveyRows;
use Tests\TestCase;

/**
 * [BE-001 volet schéma / DEC-019] Une donnée manquante reste NULL (plus de valeur inventée)
 * et la fiche porte l'indicateur « incomplète ». Données de test préfixées TEST_.
 */
class IncompleteRecordsSchemaTest extends TestCase
{
    use IsolatedCycleConnection, RefreshDatabase, SeedsTestSurveyRows;

    private const MIGRATION = 'database/migrations/2026_12_14_000008_allow_incomplete_survey_records.php';

    private const NULLABLE = [
        'recensements' => ['nombre_personnes', 'nombre_hommes', 'nombre_femmes', 'nombre_enfants', 'nombre_jeunes',
            'nombre_handicapes', 'instruction_aucun', 'instruction_primaire', 'instruction_secondaire', 'instruction_superieur'],
        'operateurs' => ['effectif_hommes', 'effectif_femmes', 'effectif_total', 'effectif_permanents', 'effectif_temporaires'],
    ];

    private function columnInfo(string $c, string $table, string $column): array
    {
        foreach (Schema::connection($c)->getColumns($table) as $info) {
            if ($info['name'] === $column) {
                return $info;
            }
        }
        $this->fail("{$table}.{$column} absente");
    }

    private function assertState(string $c, bool $applied): void
    {
        $schema = Schema::connection($c);
        foreach (self::NULLABLE as $table => $columns) {
            foreach ($columns as $column) {
                $info = $this->columnInfo($c, $table, $column);
                $this->assertSame($applied, $info['nullable'], "{$table}.{$column} nullable");
                $this->assertSame('0', trim((string) $info['default'], "'\""), "{$table}.{$column} défaut 0 conservé");
            }
        }
        foreach (['recensements', 'maisons', 'operateurs'] as $table) {
            $this->assertSame($applied, $schema->hasColumn($table, 'est_incomplet'));
            $this->assertSame($applied, $schema->hasColumn($table, 'champs_manquants'));
            $this->assertSame($applied, $schema->hasIndex($table, $table.'_est_incomplet_index'));
            // Les index DB-009 survivent à la reconstruction de table (SQLite).
            $this->assertTrue($schema->hasIndex($table, $table.'_statut_deleted_at_index'), "{$table} index DB-009");
        }
        $this->assertTrue($schema->hasIndex('membres_menage', 'membres_menage_un_chef_par_menage_unique'));
    }

    public function test_champs_inconnus_restent_null_et_fiche_marquee_incomplete(): void
    {
        $id = (string) Str::uuid();
        $rec = new Recensement;
        $rec->fill(['id' => $id, 'uuid' => $id, 'nombreHommes' => null, 'nombreFemmes' => null, 'nombrePersonnes' => null,
            'instructionAucun' => null, 'estIncomplet' => true, 'champsManquants' => ['chef_nom', 'nombre_hommes']])->save();
        $rec = $rec->fresh();
        $this->assertNull($rec->nombre_hommes);
        $this->assertNull($rec->nombre_personnes);
        $this->assertNull($rec->instruction_aucun);
        $this->assertNull($rec->chef_nom);
        $this->assertTrue($rec->est_incomplet);
        $this->assertSame(['chef_nom', 'nombre_hommes'], $rec->champs_manquants);
        $this->assertSame(1, Recensement::where('est_incomplet', true)->count());

        // Défaut conservé : saisie qui omet les compteurs → 0 et fiche complète.
        $id2 = (string) Str::uuid();
        $rec2 = Recensement::create(['id' => $id2, 'uuid' => $id2])->fresh();
        $this->assertSame(0, $rec2->nombre_hommes);
        $this->assertFalse($rec2->est_incomplet);
        $this->assertNull($rec2->champs_manquants);

        $opId = (string) Str::uuid();
        $op = Operateur::create(['id' => $opId, 'uuid' => $opId, 'effectif_total' => null, 'effectif_hommes' => null,
            'est_incomplet' => true, 'champs_manquants' => ['categorie_id']])->fresh();
        $this->assertNull($op->effectif_total);
        $this->assertTrue($op->est_incomplet);

        $maison = Maison::create(['est_incomplet' => true, 'champs_manquants' => ['carre_id']])->fresh();
        $this->assertTrue($maison->est_incomplet);
        $this->assertNull($maison->carre_id);
    }

    public function test_cycle_migrate_rollback_migrate_et_refus_si_valeurs_inconnues(): void
    {
        $c = $this->makeCycleConnection('db_cycle_dec019');
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertState($c, true);
        $ids = $this->seedTestSurveyRows($c);
        $before = $this->surveyCounts($c);

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertState($c, false);
        $this->assertSame($before, $this->surveyCounts($c));
        $rec = DB::connection($c)->table('recensements')->where('id', $ids['recensement'])->first();
        $this->assertSame([2, 3, 5], [(int) $rec->nombre_hommes, (int) $rec->nombre_femmes, (int) $rec->nombre_personnes]);

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertState($c, true);
        $this->assertSame($before, $this->surveyCounts($c));
        // Les FK enfants (membres_menage → recensements) restent effectives après reconstruction.
        $fks = collect(Schema::connection($c)->getForeignKeys('membres_menage'))->pluck('foreign_table')->all();
        $this->assertContains('recensements', $fks);

        // Valeur inconnue enregistrée : le retour arrière est refusé, rien n'est modifié.
        DB::connection($c)->table('recensements')->where('id', $ids['recensement'])->update(['nombre_hommes' => null]);
        try {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true]);
            $this->fail('Le retour arrière aurait dû être refusé (valeur NULL).');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Retour arrière refusé', $e->getMessage());
        }
        $this->assertState($c, true);

        // Fiche marquée incomplète : refus également.
        DB::connection($c)->table('recensements')->where('id', $ids['recensement'])->update(['nombre_hommes' => 2]);
        DB::connection($c)->table('maisons')->where('id', $ids['maison'])->update(['est_incomplet' => true]);
        try {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true]);
            $this->fail('Le retour arrière aurait dû être refusé (fiche incomplète).');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('marquées incomplètes', $e->getMessage());
        }
        $this->assertState($c, true);

        DB::purge($c);
    }
}
