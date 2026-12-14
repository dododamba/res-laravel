<?php

namespace Tests\Feature\Database;

use App\Models\Maison;
use App\Models\MembreMenage;
use App\Models\Operateur;
use App\Models\Recensement;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\Feature\Database\Concerns\SeedsTestSurveyRows;
use Tests\TestCase;

/**
 * [DB-005 / DEC-014] Table membres_menage : membres stockés un par un, un seul « Chef »
 * actif par ménage garanti par la base ; champs mobiles auparavant perdus.
 * Données de test préfixées TEST_.
 */
class MembresMenageSchemaTest extends TestCase
{
    use IsolatedCycleConnection, RefreshDatabase, SeedsTestSurveyRows;

    private const MIGRATIONS = [
        'database/migrations/2026_12_14_000006_create_membres_menage_table.php',
        'database/migrations/2026_12_14_000007_add_lost_mobile_fields_to_survey_tables.php',
    ];

    private const NEW_COLUMNS = [
        'recensements' => ['besoins_autres'],
        'maisons' => ['titre_foncier', 'permis_construire'],
        'operateurs' => ['situation_fiscale', 'statut_local', 'date_creation_activite'],
    ];

    private function menage(): Recensement
    {
        $id = (string) Str::uuid();

        return Recensement::create(['id' => $id, 'uuid' => $id, 'nom_recensement' => 'TEST_Menage']);
    }

    private function assertUniqueViolation(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail($message);
        } catch (QueryException $e) {
            $this->assertMatchesRegularExpression('/unique|duplicate/i', $e->getMessage());
        }
    }

    public function test_membres_stockes_individuellement_et_relation_chef(): void
    {
        $rec = $this->menage();
        MembreMenage::factory()->chef()->create(['recensement_id' => $rec->id, 'ordre' => 1, 'nom' => 'TEST_Chef']);
        MembreMenage::factory()->create(['recensement_id' => $rec->id, 'ordre' => 2, 'lien' => 'Epouse', 'sexe' => 'F']);
        MembreMenage::factory()->create(['recensement_id' => $rec->id, 'ordre' => 3, 'lien' => 'Enfant']);

        $rec->refresh();
        $this->assertCount(3, $rec->membres);
        $this->assertSame([1, 2, 3], $rec->membres->pluck('ordre')->all());
        $this->assertSame('TEST_Chef', $rec->chef->nom);
        $this->assertTrue($rec->chef->estChef());
        $this->assertSame(1, $rec->chef->fresh()->version);
    }

    public function test_un_seul_chef_actif_par_menage_garanti_par_la_base(): void
    {
        $rec = $this->menage();
        $chef = MembreMenage::factory()->chef()->create(['recensement_id' => $rec->id]);

        // Variantes de casse et d'espaces : même règle que la colonne générée.
        foreach (['Chef', 'chef', ' CHEF '] as $lien) {
            $this->assertUniqueViolation(
                fn () => MembreMenage::factory()->create(['recensement_id' => $rec->id, 'lien' => $lien]),
                "Un deuxième chef « {$lien} » aurait dû être refusé par la base."
            );
        }
        // Passer un membre existant en « Chef » est aussi refusé.
        $enfant = MembreMenage::factory()->create(['recensement_id' => $rec->id, 'lien' => 'Enfant']);
        $this->assertUniqueViolation(fn () => $enfant->update(['lien' => 'Chef']), 'Changement de lien en Chef aurait dû être refusé.');

        // Un chef dans un AUTRE ménage est permis ; plusieurs non-chefs et des liens vides aussi.
        $autre = $this->menage();
        MembreMenage::factory()->chef()->create(['recensement_id' => $autre->id]);
        MembreMenage::factory()->count(2)->create(['recensement_id' => $rec->id, 'lien' => null]);

        // Remplacement du chef : l'ancien supprimé logiquement libère la place.
        $chef->delete();
        $nouveau = MembreMenage::factory()->chef()->create(['recensement_id' => $rec->id, 'nom' => 'TEST_NouveauChef']);
        $this->assertSame($nouveau->id, $rec->fresh()->chef->id);
        $this->assertSame(1, MembreMenage::onlyTrashed()->where('recensement_id', $rec->id)->count());

        // Restaurer l'ancien chef créerait deux chefs actifs : refusé.
        $this->assertUniqueViolation(fn () => $chef->restore(), 'Restauration d\'un second chef aurait dû être refusée.');
    }

    public function test_menage_sans_chef_et_champs_vides_acceptes(): void
    {
        // DEC-019 : un ménage sans chef ni données descriptives est stockable (fiche incomplète).
        $rec = $this->menage();
        MembreMenage::create(['recensement_id' => $rec->id]);
        $this->assertNull($rec->fresh()->chef);
        $this->assertCount(1, $rec->fresh()->membres);
    }

    public function test_suppression_physique_dun_menage_avec_membres_refusee(): void
    {
        $rec = $this->menage();
        MembreMenage::factory()->create(['recensement_id' => $rec->id]);
        try {
            DB::table('recensements')->where('id', $rec->id)->delete();
            $this->fail('La suppression physique du ménage aurait dû être refusée (RESTRICT).');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('constraint', $e->getMessage());
        }
        $this->assertSame(1, MembreMenage::where('recensement_id', $rec->id)->count());
    }

    public function test_champs_mobiles_auparavant_perdus_ont_une_colonne(): void
    {
        $rec = $this->menage();
        $rec->fill(['besoinsAutres' => 'TEST_Pont'])->save();
        $this->assertSame('TEST_Pont', $rec->fresh()->besoins_autres);

        $maison = Maison::create(['adresse' => 'TEST_Adresse', 'titre_foncier' => 'TEST_TF', 'permis_construire' => 'TEST_PC']);
        $this->assertSame('TEST_TF', $maison->fresh()->titre_foncier);
        $this->assertSame('TEST_PC', $maison->fresh()->permis_construire);

        $id = (string) Str::uuid();
        $op = Operateur::create(['id' => $id, 'uuid' => $id, 'nom_commercial' => 'TEST_Op',
            'situation_fiscale' => 'TEST_SF', 'statut_local' => 'TEST_Loue', 'date_creation_activite' => '2020-05-01']);
        $op = $op->fresh();
        $this->assertSame('TEST_SF', $op->situation_fiscale);
        $this->assertSame('2020-05-01', $op->date_creation_activite->format('Y-m-d'));
    }

    public function test_cycle_migrate_rollback_migrate_et_refus_si_donnees(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db005');
        $schema = Schema::connection($c);
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $ids = $this->seedTestSurveyRows($c);
        $before = $this->surveyCounts($c);

        // Table vide et colonnes vides : retour arrière complet puis ré-application.
        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATIONS, '--force' => true])->assertExitCode(0);
        $this->assertFalse($schema->hasTable('membres_menage'));
        foreach (self::NEW_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertFalse($schema->hasColumn($table, $column), "{$table}.{$column}");
            }
        }
        $this->assertSame($before, $this->surveyCounts($c));

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATIONS, '--force' => true])->assertExitCode(0);
        $this->assertTrue($schema->hasTable('membres_menage'));
        $this->assertSame($before, $this->surveyCounts($c));

        // Contrainte « un seul chef » effective sur ce moteur aussi.
        $db = DB::connection($c);
        $row = fn (string $lien) => ['id' => (string) Str::uuid(), 'recensement_id' => $ids['recensement'], 'lien' => $lien,
            'nom' => 'TEST_Membre', 'created_at' => now(), 'updated_at' => now()];
        $db->table('membres_menage')->insert($row('Chef'));
        $db->table('membres_menage')->insert($row('Enfant'));
        $this->assertUniqueViolation(fn () => $db->table('membres_menage')->insert($row('chef')), 'Second chef accepté sur '.$c);
        // Suppression logique du chef : la colonne générée est recalculée et libère la place.
        $db->table('membres_menage')->where('lien', 'Chef')->update(['deleted_at' => now()]);
        $db->table('membres_menage')->insert($row(' CHEF '));
        $this->assertUniqueViolation(
            fn () => $db->table('membres_menage')->where('lien', 'Chef')->update(['deleted_at' => null]),
            'Restauration d\'un second chef acceptée sur '.$c
        );

        // Données présentes : le retour arrière est refusé et rien n'est supprimé.
        try {
            $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATIONS, '--force' => true]);
            $this->fail('Le retour arrière aurait dû être refusé : membres_menage contient des données.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Retour arrière refusé', $e->getMessage());
        }
        $this->assertTrue($schema->hasTable('membres_menage'));
        $this->assertSame(3, $db->table('membres_menage')->count());

        DB::purge($c);
    }
}
