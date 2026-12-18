<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\Feature\Database\Concerns\SeedsTestSurveyRows;
use Tests\TestCase;

/**
 * [FORM-001] maisons.quartier_id : cycle migrate → rollback → migrate sur une base isolée, données conservées,
 * et refus du retour arrière quand il ferait perdre le quartier d'une fiche sans carré.
 */
class MaisonsQuartierColumnTest extends TestCase
{
    use IsolatedCycleConnection, SeedsTestSurveyRows;

    private const PATH = ['database/migrations/2026_12_18_000001_add_quartier_id_to_maisons_table.php'];

    public function test_cycle_conserve_les_donnees_et_refuse_une_perte(): void
    {
        $c = $this->makeCycleConnection('db_cycle_form001');
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertTrue(Schema::connection($c)->hasColumn('maisons', 'quartier_id'));
        $ids = $this->seedTestSurveyRows($c);
        $avant = DB::connection($c)->table('maisons')->orderBy('id')->get();

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::PATH, '--force' => true])->assertExitCode(0);
        $this->assertFalse(Schema::connection($c)->hasColumn('maisons', 'quartier_id'));
        $this->assertSame($avant->count(), DB::connection($c)->table('maisons')->count());

        $this->artisan('migrate', ['--database' => $c, '--path' => self::PATH, '--force' => true])->assertExitCode(0);
        $this->assertEquals($avant, DB::connection($c)->table('maisons')->orderBy('id')->get()->map(
            fn ($r) => (object) array_replace(array_flip(array_keys((array) $avant->first())), (array) $r)));

        // Une fiche localisée par ce seul quartier : le retour arrière la lui ferait perdre, il est refusé.
        $q = (string) Str::uuid();
        DB::connection($c)->table('quartiers')->insert(['id' => $q, 'uuid' => $q, 'nom' => 'TEST_Q_FORM', 'code' => 'TEST-QF', 'slug' => 'test-qf', 'created_at' => now(), 'updated_at' => now()]);
        DB::connection($c)->table('maisons')->where('id', $ids['maison'])->update(['carre_id' => null, 'quartier_id' => $q]);
        try {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::PATH, '--force' => true])->run();
            $this->fail('Le retour arrière aurait dû être refusé.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Retour arrière refusé', $e->getMessage());
        }
        $this->assertSame($q, DB::connection($c)->table('maisons')->where('id', $ids['maison'])->value('quartier_id'));
        DB::purge($c);
    }
}
