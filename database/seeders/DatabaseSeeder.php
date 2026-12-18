<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Exécute le peuplement global de la base de données.
     */
    public function run(): void
    {
        $this->call([
            // 1. Initialisation des Rôles & Permissions système (Spatie/Custom RBAC)
            RoleAndPermissionSeeder::class,

            // 2. Initialisation des paramètres métiers et géographiques initiaux
            ParameterSeeder::class,

            // 3. Comptes de démonstration (mot de passe connu) : créés UNIQUEMENT en
            //    environnement local/testing ; ignorés ailleurs (garde dans UserSeeder, OPS-009).
            UserSeeder::class,

            // 4. Initialisation du tableau officiel des taxes municipales
            TaxeSeeder::class,

            // 5. Carrés : complète à 20 chaque quartier déjà présent en base
            CarreSeeder::class,
        ]);
    }
}
