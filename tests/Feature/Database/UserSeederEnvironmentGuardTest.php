<?php

namespace Tests\Feature\Database;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * [OPS-009] Les comptes de démonstration à mot de passe connu ne sont créés
 * qu'en environnement local/testing ; les référentiels restent semés partout.
 */
class UserSeederEnvironmentGuardTest extends TestCase
{
    use RefreshDatabase;

    private const DEMO_EMAILS = ['superadmin@recensement.gov', 'admin@recensement.gov', 'recenseur@recensement.gov'];

    private function runDatabaseSeederIn(string $environment): void
    {
        $original = $this->app['env'];
        $this->app['env'] = $environment;

        try {
            $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->run();
        } finally {
            $this->app['env'] = $original;
        }
    }

    public static function environnementsReels(): array
    {
        return [['production'], ['staging'], ['preprod']];
    }

    /** @dataProvider environnementsReels */
    public function test_aucun_compte_de_demonstration_hors_local_testing(string $environment): void
    {
        $this->runDatabaseSeederIn($environment);

        $this->assertSame(0, DB::table('users')->whereIn('email', self::DEMO_EMAILS)->count());
        $this->assertSame(0, DB::table('agents')->where('matricule', 'AGT-2026-0001')->count());
        // Les seeders de référentiels continuent de s'exécuter.
        $this->assertGreaterThan(0, DB::table('roles')->count());
        $this->assertGreaterThan(0, DB::table('fonctions')->count());
        $this->assertGreaterThan(0, DB::table('taxes')->count());
    }

    public function test_comptes_de_demonstration_crees_en_testing(): void
    {
        $this->runDatabaseSeederIn('testing');

        $this->assertSame(3, DB::table('users')->whereIn('email', self::DEMO_EMAILS)->count());
    }
}
