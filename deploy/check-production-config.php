<?php

/*
 * Contrôle de la configuration de production (lecture seule, aucune connexion à la base).
 *
 * Usage, depuis la racine de l'application :  php deploy/check-production-config.php
 * Code de sortie : 0 = aucun point bloquant ; 1 = au moins un point bloquant (KO).
 *
 * Lit la configuration telle que Laravel la voit (cache de configuration compris).
 * N'affiche JAMAIS de valeur secrète : seulement « défini / non défini ».
 */

$root = dirname(__DIR__);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$ko = 0;
$warn = 0;
$line = function (string $level, string $label, string $detail) use (&$ko, &$warn): void {
    if ($level === 'KO') {
        $ko++;
    }
    if ($level === 'AVERT') {
        $warn++;
    }
    printf("[%-5s] %-34s %s\n", $level, $label, $detail);
};
$check = fn (bool $ok, string $label, string $detail, string $failLevel = 'KO') => $line($ok ? 'OK' : $failLevel, $label, $detail);

// --- PHP et extensions (exigées par composer.lock pour les paquets installés sans --dev) ---
// composer.lock contient des paquets symfony 8.1 (clock, css-selector, event-dispatcher, string,
// translation) qui exigent PHP >= 8.4.1, bien que composer.json annonce ^8.2 (OPS-019).
$check(version_compare(PHP_VERSION, '8.4.1', '>='), 'PHP >= 8.4.1 (composer.lock)', PHP_VERSION);
foreach (['ctype', 'dom', 'exif', 'fileinfo', 'filter', 'hash', 'iconv', 'json', 'libxml', 'mbstring', 'openssl', 'pcre', 'pdo', 'pdo_mysql', 'session', 'tokenizer', 'zlib'] as $ext) {
    $check(extension_loaded($ext), "extension $ext", extension_loaded($ext) ? 'chargée' : 'ABSENTE');
}
$check(extension_loaded('gd') || extension_loaded('imagick'), 'extension gd ou imagick', 'conversions d\'images (Media Library)');
// OPS-012 : bootstrap/mb-polyfill.php remplace mb_substr par substr si mbstring manque
// (noms accentués tronqués au milieu d'un caractère). mbstring réel obligatoire.
$mb = (new ReflectionFunction('mb_substr'))->isInternal();
$check($mb, 'mb_substr natif (OPS-012)', $mb ? 'extension mbstring réelle' : 'POLYFILL actif : installer php-mbstring');

// --- Application ---
$check(config('app.env') === 'production', 'APP_ENV', (string) config('app.env'));
$check(config('app.debug') === false, 'APP_DEBUG', config('app.debug') ? 'true (traces exposées)' : 'false');
$key = (string) config('app.key');
$check($key !== '' && strlen(base64_decode(substr($key, 7), true) ?: '') === 32, 'APP_KEY', $key === '' ? 'NON définie' : 'définie');
$check($key !== 'base64:glX0gCWy6MhoTjWV3kHXjD4pO8fie0N68S3Pl4r4NO0=', 'APP_KEY ≠ clé publique de test', 'phpunit.xml');
$url = (string) config('app.url');
$check(str_starts_with($url, 'https://'), 'APP_URL en https', $url);
$check(! preg_match('#localhost|127\.0\.0\.1#', $url), 'APP_URL sans localhost', $url);

// --- Base de données ---
$conn = (string) config('database.default');
$check(in_array($conn, ['mysql', 'mariadb'], true), 'DB_CONNECTION', $conn);
$db = (array) config("database.connections.$conn");
$check(($db['password'] ?? '') !== '' && ! in_array($db['password'] ?? '', ['change_me', 'password', 'secret', 'root'], true), 'DB_PASSWORD', ($db['password'] ?? '') === '' ? 'VIDE' : 'défini (valeur non affichée)');
$check(! in_array($db['username'] ?? '', ['root', ''], true), 'DB_USERNAME ≠ root', 'compte applicatif dédié attendu');

// --- Valeurs du modèle non remplacées (deploy/env.production.example) ---
$placeholders = array_filter([
    'DB_DATABASE' => $db['database'] ?? '', 'DB_USERNAME' => $db['username'] ?? '', 'DB_PASSWORD' => $db['password'] ?? '',
    'TRUSTED_PROXIES' => is_array($tp0 = config('trustedproxy.proxies')) ? implode(',', $tp0) : (string) $tp0,
    'APP_URL' => $url,
], fn ($v) => str_contains((string) $v, 'A_RENSEIGNER'));
$check($placeholders === [], 'aucune valeur A_RENSEIGNER', $placeholders === [] ? 'aucune' : implode(', ', array_keys($placeholders)));

// --- Session et cookies ---
$check(config('session.secure') === true, 'SESSION_SECURE_COOKIE', var_export(config('session.secure'), true));
$check(config('session.http_only') === true, 'SESSION_HTTP_ONLY', var_export(config('session.http_only'), true));
$check(in_array(config('session.same_site'), ['lax', 'strict'], true), 'SESSION_SAME_SITE', var_export(config('session.same_site'), true));
$check(in_array(config('session.driver'), ['database', 'file', 'redis', 'memcached'], true), 'SESSION_DRIVER', (string) config('session.driver'));

// --- CORS (config/cors.php, a03) ---
$origins = (array) config('cors.allowed_origins');
$check(! in_array('*', $origins, true), 'CORS sans « * »', implode(',', $origins));
$dev = array_filter($origins, fn ($o) => (bool) preg_match('#:(8100|4200|3000|5173)$#', $o));
$check($dev === [], 'CORS sans origine de développement', $dev === [] ? 'aucune' : implode(',', $dev));
$check(config('cors.supports_credentials') === false, 'CORS sans credentials', var_export(config('cors.supports_credentials'), true));

// --- Proxy, journaux, cache, file d'attente ---
$tp = config('trustedproxy.proxies');
$check($tp !== null, 'TRUSTED_PROXIES', $tp === null ? 'non défini : correct UNIQUEMENT sans proxy inverse' : (string) (is_array($tp) ? implode(',', $tp) : $tp), 'AVERT');
$check($tp !== '*' && $tp !== '**', 'TRUSTED_PROXIES ≠ *', 'préférer l\'adresse du proxy', 'AVERT');
$check(config('logging.default') !== 'stack' || config('logging.channels.stack.channels') !== ['single'], 'LOG_CHANNEL avec rotation', (string) config('logging.default'), 'AVERT');
$level = (string) config('logging.channels.'.config('logging.default').'.level', 'debug');
$check($level !== 'debug', 'LOG_LEVEL ≠ debug', $level, 'AVERT');
$check(! in_array(config('cache.default'), ['array', 'null'], true), 'CACHE_STORE persistant', (string) config('cache.default').' (limitation de débit et verrous en dépendent)');
$check((int) config('sanctum.expiration') > 0, 'SANCTUM_EXPIRATION', (string) config('sanctum.expiration').' min');
$check(config('mail.default') !== 'array', 'MAIL_MAILER', (string) config('mail.default'), 'AVERT');

// --- Fichiers ---
foreach (['storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'storage/app/public', 'bootstrap/cache'] as $dir) {
    $check(is_dir("$root/$dir") && is_writable("$root/$dir"), "écriture $dir", is_writable("$root/$dir") ? 'oui' : 'NON');
}
$check(is_link("$root/public/storage") || is_dir("$root/public/storage"), 'public/storage (storage:link)', is_link("$root/public/storage") ? 'lien présent' : 'absent', 'AVERT');
if (is_file("$root/.env") || is_link("$root/.env")) {
    $perms = fileperms(realpath("$root/.env")) & 0777;
    $check(($perms & 0007) === 0, 'droits de .env', sprintf('%o (attendu 640 ou 600)', $perms));
}

printf("\nRésultat : %d KO, %d avertissement(s).\n", $ko, $warn);
exit($ko > 0 ? 1 : 0);
