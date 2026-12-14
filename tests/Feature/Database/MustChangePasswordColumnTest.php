<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Database\Concerns\IsolatedCycleConnection;
use Tests\Feature\Database\Concerns\SeedsTestSurveyRows;
use Tests\TestCase;

/**
 * [DB-021] Colonne users.must_change_password (booléen, défaut false, non assignable en masse).
 * Données de test préfixées TEST_.
 */
class MustChangePasswordColumnTest extends TestCase
{
    use IsolatedCycleConnection, RefreshDatabase, SeedsTestSurveyRows;

    private const MIGRATION = 'database/migrations/2026_12_14_000009_add_must_change_password_to_users_table.php';

    public function test_defaut_false_et_pose_explicite(): void
    {
        $user = User::create(['email' => 'test_mcp@example.test', 'password' => 'TEST_password_1', 'must_change_password' => true]);
        $this->assertFalse($user->fresh()->must_change_password, 'défaut false ; non assignable en masse');

        $user->must_change_password = true;
        $user->save();
        $this->assertTrue($user->fresh()->must_change_password);
    }

    public function test_cycle_migrate_rollback_migrate(): void
    {
        $c = $this->makeCycleConnection('db_cycle_db021');
        $schema = Schema::connection($c);
        $this->artisan('migrate', ['--database' => $c, '--force' => true])->assertExitCode(0);
        $this->assertTrue($schema->hasColumn('users', 'must_change_password'));
        $ids = $this->seedTestSurveyRows($c);
        $before = $this->surveyCounts($c);

        $this->artisan('migrate:rollback', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertFalse($schema->hasColumn('users', 'must_change_password'));
        $this->assertSame($before, $this->surveyCounts($c));

        $this->artisan('migrate', ['--database' => $c, '--path' => self::MIGRATION, '--force' => true])->assertExitCode(0);
        $this->assertTrue($schema->hasColumn('users', 'must_change_password'));
        $this->assertSame($before, $this->surveyCounts($c));
        $this->assertSame(0, (int) DB::connection($c)->table('users')->where('id', $ids['user'])->value('must_change_password'));

        DB::purge($c);
    }
}
