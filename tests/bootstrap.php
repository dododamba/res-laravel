<?php

/*
|--------------------------------------------------------------------------
| Bootstrap de la suite de tests (QA-004)
|--------------------------------------------------------------------------
|
| storage/testing.sqlite n'est plus versionné (OPS-013). Sur un clone neuf,
| la suite échouait entièrement (« Database file ... does not exist »).
| Ce bootstrap crée le fichier SQLite de test VIDE s'il est absent, avant
| que Laravel ne démarre. Il n'écrit rien d'autre et n'agit que si :
|   - APP_ENV vaut « testing » (posé par phpunit.xml) ;
|   - la connexion est sqlite ;
|   - DB_DATABASE désigne un fichier (pas « :memory: ») qui n'existe pas encore.
| Les migrations restent faites par RefreshDatabase, sur cette seule base.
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

    $isAbsolute = str_starts_with($database, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $database) === 1;
    $path = $isAbsolute ? $database : dirname(__DIR__).DIRECTORY_SEPARATOR.$database;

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
