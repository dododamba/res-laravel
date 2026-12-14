<?php

/*
|--------------------------------------------------------------------------
| Bootstrap de la suite de tests (QA-004, QA-006)
|--------------------------------------------------------------------------
|
| QA-006 — une base SQLite de test PAR PROCESSUS.
|   Auparavant, toutes les exécutions partageaient storage/testing.sqlite. RefreshDatabase lance
|   `migrate:fresh` au premier test de chaque processus : deux `php artisan test` simultanés
|   (deux agents, deux terminaux) effaçaient la base l'un de l'autre en pleine transaction
|   → « database disk image is malformed » sur toute la suite.
|   phpunit.xml déclare désormais DB_DATABASE avec le jeton « {pid} » ; ce bootstrap le remplace
|   par « <pid>-<aléa> », exporte la valeur (getenv/putenv, $_ENV, $_SERVER : les processus enfants
|   héritent de la même base), crée le fichier vide et le supprime à la fin du processus.
|   Les fichiers orphelins d'un processus tué (> 6 h) sont nettoyés au lancement suivant.
|   Une valeur DB_DATABASE fournie par l'environnement (ex. base isolée imposée par 00, `:memory:`)
|   prime sur phpunit.xml et n'est jamais réécrite.
|
| QA-004 — clone neuf : le fichier SQLite de test est créé VIDE s'il est absent, avant que
|   Laravel ne démarre.
|
| Garde-fous : n'agit que si APP_ENV vaut « testing » et la connexion est sqlite ; n'écrit
| que le fichier de base de test (et ses fichiers -journal/-wal/-shm) ; les migrations restent
| faites par RefreshDatabase. Les tests MariaDB jetables (DB_CYCLE_MYSQL_PORT) ne sont pas concernés.
*/

require __DIR__.'/../vendor/autoload.php';

(static function (): void {
    $env = static fn (string $key): ?string => ($v = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key)) === false ? null : $v;

    if ($env('APP_ENV') !== 'testing' || ($env('DB_CONNECTION') ?? 'sqlite') !== 'sqlite') {
        return;
    }

    $database = $env('DB_DATABASE');
    if ($database === null || $database === '' || $database === ':memory:' || str_contains($database, 'mode=memory')) {
        return;
    }

    $root = dirname(__DIR__);
    $toPath = static function (string $db) use ($root): string {
        $isAbsolute = str_starts_with($db, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $db) === 1;

        return $isAbsolute ? $db : $root.DIRECTORY_SEPARATOR.$db;
    };

    // QA-006 : base propre au processus.
    if (str_contains($database, '{pid}')) {
        $pattern = $toPath($database);
        $dir = dirname($pattern);

        // Orphelins d'exécutions interrompues (kill, Ctrl-C) : plus de 6 h → supprimés.
        $glob = glob(str_replace('{pid}', '*', $pattern).'*') ?: [];
        foreach ($glob as $stale) {
            if (is_file($stale) && filemtime($stale) !== false && filemtime($stale) < time() - 6 * 3600) {
                @unlink($stale);
            }
        }

        $database = str_replace('{pid}', getmypid().'-'.bin2hex(random_bytes(4)), $database);
        putenv('DB_DATABASE='.$database);
        $_ENV['DB_DATABASE'] = $database;
        $_SERVER['DB_DATABASE'] = $database;

        $file = $toPath($database);
        $owner = getmypid();
        register_shutdown_function(static function () use ($file, $owner): void {
            if (getmypid() !== $owner) {
                return; // processus forké : seul le créateur nettoie
            }
            foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
                if (is_file($file.$suffix)) {
                    @unlink($file.$suffix);
                }
            }
        });

        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            fwrite(STDERR, "[tests/bootstrap.php] Impossible de créer le dossier {$dir}\n");

            return;
        }
    }

    // QA-004 : fichier absent (clone neuf) → créé vide.
    $path = $toPath($database);
    if (file_exists($path)) {
        return;
    }

    $dir = dirname($path);
    if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
        fwrite(STDERR, "[tests/bootstrap.php] Impossible de créer le dossier {$dir}\n");

        return;
    }

    if (touch($path) === false) {
        fwrite(STDERR, "[tests/bootstrap.php] Impossible de créer la base de test {$path}\n");
    }
})();
