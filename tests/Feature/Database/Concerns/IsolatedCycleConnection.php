<?php

namespace Tests\Feature\Database\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Connexion de base de données ISOLÉE pour les tests de cycle
 * migrate → migrate:rollback → migrate (a02).
 *
 * Par défaut : SQLite en mémoire (aucun fichier, aucune base existante touchée).
 *
 * Option MySQL/MariaDB JETABLE : si la variable d'environnement DB_CYCLE_MYSQL_PORT est
 * définie, la connexion vise 127.0.0.1:<port> (utilisateur DB_CYCLE_MYSQL_USER, défaut root,
 * mot de passe DB_CYCLE_MYSQL_PASSWORD, défaut vide ; pilote DB_CYCLE_MYSQL_DRIVER, défaut
 * « mysql » comme .env.example, « mariadb » possible) et une base NEUVE au nom aléatoire
 * préfixé « a02_cycle_ » est créée pour chaque test. Hôte, port, base et identifiants sont
 * tous fixés ici : rien n'est hérité de .env (aucun risque de viser la base réelle).
 * À n'utiliser qu'avec un serveur de test jetable, jamais le serveur 3306 du poste.
 */
trait IsolatedCycleConnection
{
    protected function cycleDriver(): string
    {
        return getenv('DB_CYCLE_MYSQL_PORT') ? 'mysql' : 'sqlite';
    }

    protected function makeCycleConnection(string $name): string
    {
        $port = getenv('DB_CYCLE_MYSQL_PORT');

        if (! $port) {
            config(['database.connections.'.$name => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ]]);

            return $name;
        }

        if ((int) $port === 3306) {
            $this->fail('DB_CYCLE_MYSQL_PORT=3306 refusé : réservé au serveur du poste, utiliser une instance jetable.');
        }

        $database = 'a02_cycle_'.Str::lower(Str::random(10));
        $base = [
            'driver' => getenv('DB_CYCLE_MYSQL_DRIVER') ?: 'mysql', 'url' => null, 'host' => '127.0.0.1', 'port' => (int) $port,
            'username' => getenv('DB_CYCLE_MYSQL_USER') ?: 'root',
            'password' => getenv('DB_CYCLE_MYSQL_PASSWORD') ?: '',
            'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => null, 'options' => [],
        ];

        config(['database.connections.'.$name.'_bootstrap' => $base + ['database' => null]]);
        DB::connection($name.'_bootstrap')->statement('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        DB::purge($name.'_bootstrap');

        config(['database.connections.'.$name => $base + ['database' => $database]]);

        return $name;
    }
}
