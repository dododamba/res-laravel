<?php

namespace Tests\Feature\Database;

use App\Models\HistoriqueRecensement;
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
 * [DB-004] Colonnes de suivi de sync (version, client_updated_at, device_id, synced_at, sync_hash)
 * sur recensements, maisons, operateurs ; [DEC-010] colonnes de resoumission sur historique_*.
 * Données de test préfixées TEST_.
 */
class SyncTrackingColumnsTest extends TestCase
{
    use IsolatedCycleConnection, RefreshDatabase, SeedsTestSurveyRows;

    private const MIGRATIONS = [
        'database/migrations/2026_12_14_000004_add_sync_tracking_columns_to_survey_tables.php',
        'database/migrations/2026_12_14_000005_add_resubmission_columns_to_historique_tables.php',
    ];

    private const SYNC_COLUMNS = ['version', 'client_updated_at', 'device_id', 'synced_at', 'sync_hash'];

    private const HISTORY_COLUMNS = ['statut_precedent', 'statut_nouveau', 'source', 'validateur_precedent_id', 'date_validation_precedente'];

    private function assertColumns(string $c, bool $present): void
    {
        $schema = Schema::connection($c);
        foreach (['recensements', 'maisons', 'operateurs'] as $table) {
            foreach (self::SYNC_COLUMNS as $column) {
                $this->assertSame($present, $schema->hasColumn($table, $column), "{$table}.{$column}");
            }
        }
        foreach (['historique_recensements', 'historique_maisons', 'historique_operateurs'] as $table) {
            foreach (self::HISTORY_COLUMNS as $column) {
                $this->assertSame($present, $schema->hasColumn($table, $column), "{$table}.{$column}");
            }
        }
    }

    public function test_cycle_migrate_rollback_migrate_conserve_les_donnees(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db004');
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertColumns($c, true);

        $ids = $this->seedTestSurveyRows($c);
        $before = $this->surveyCounts($c);

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATIONS, '--force' => true])->assertExitCode(0);
        $this->assertColumns($c, false);
        $this->assertSame($before, $this->surveyCounts($c));

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATIONS, '--force' => true])->assertExitCode(0);
        $this->assertColumns($c, true);
        $this->assertSame($before, $this->surveyCounts($c));

        // Lignes préexistantes : version 1, champs de suivi vides, données métier intactes.
        $rec = DB::connection($c)->table('recensements')->where('id', $ids['recensement'])->first();
        $this->assertSame(1, (int) $rec->version);
        $this->assertNull($rec->synced_at);
        $this->assertSame('TEST_Chef', $rec->chef_nom);
        $this->assertSame('valide', $rec->statut);

        DB::purge($c);
    }

    public function test_suivi_de_sync_tenu_par_le_serveur_et_historique_de_resoumission(): void
    {
        $id = (string) Str::uuid();
        $rec = new Recensement;
        // Le mobile envoie « version » dans son corps : il ne doit pas être repris par fill().
        $rec->fill(['id' => $id, 'uuid' => $id, 'chefNom' => 'TEST_Chef', 'version' => 99, 'syncedAt' => now(),
            'deviceId' => 'TEST_DEVICE', 'clientUpdatedAt' => '2026-12-01 10:00:00']);
        $this->assertNull($rec->version);
        $this->assertNull($rec->synced_at);
        $this->assertSame('TEST_DEVICE', $rec->device_id);
        $rec->save();
        $rec->refresh();
        $this->assertSame(1, $rec->version, 'version par défaut = 1');
        $this->assertSame('2026-12-01 10:00:00', $rec->client_updated_at->format('Y-m-d H:i:s'));

        $rec->forceFill(['version' => $rec->version + 1, 'synced_at' => now(), 'sync_hash' => hash('sha256', 'TEST')])->save();
        $this->assertSame(2, $rec->fresh()->version);

        $maison = Maison::create(['adresse' => 'TEST_Adresse', 'device_id' => 'TEST_DEVICE', 'version' => 7]);
        $this->assertSame(1, $maison->fresh()->version);
        $this->assertSame('TEST_DEVICE', $maison->fresh()->device_id);

        $opId = (string) Str::uuid();
        $op = Operateur::create(['id' => $opId, 'uuid' => $opId, 'nom_commercial' => 'TEST_Op', 'version' => 5, 'device_id' => 'TEST_DEVICE']);
        $this->assertSame(1, $op->fresh()->version);

        // DEC-010 : l'état de validation remplacé est historisé.
        $hist = HistoriqueRecensement::create([
            'recensement_id' => $id, 'action' => 'TEST_resoumission', 'source' => 'resoumission_terrain',
            'statut_precedent' => 'valide', 'statut_nouveau' => 'soumis',
            'date_validation_precedente' => '2026-12-10 09:00:00', 'details' => ['version_remplacee' => ['chef_nom' => 'TEST_Ancien']],
        ]);
        $hist = $hist->fresh();
        $this->assertSame('resoumission_terrain', $hist->source);
        $this->assertSame('valide', $hist->statut_precedent);
        $this->assertSame('2026-12-10 09:00:00', $hist->date_validation_precedente->format('Y-m-d H:i:s'));
        $this->assertSame('TEST_Ancien', $hist->details['version_remplacee']['chef_nom']);
    }
}
