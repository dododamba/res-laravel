#!/bin/bash
# a11 — serveur Laravel JETABLE pour le bout en bout mobile → Laravel (règle OPS-016).
# Usage : WORK=<dossier jetable> LARAVEL=<worktree laravel-app SANS .env> ./run_server.sh
#   - base SQLite neuve dans $WORK (jamais .env, jamais une base réelle) ;
#   - migrations + RoleAndPermissionSeeder, ParameterSeeder, TaxeSeeder (pas UserSeeder) ;
#   - données TEST_ : quartier/carré/secteur, agent ROLE_ENQUETEUR au mot de passe initial (must_change_password),
#     affectation active, un quartier leurre trié en premier (MOB-010) ;
#   - php -S 127.0.0.1:8765, CORS ouvert au seul runner Karma (http://localhost:9876).
# Arrêt : kill $(cat $WORK/server.pid) ; puis supprimer $WORK.
set -euo pipefail
: "${WORK:?WORK requis}"; : "${LARAVEL:?LARAVEL requis}"
[ -e "$LARAVEL/.env" ] && { echo "Refus : $LARAVEL/.env existe (utiliser un worktree sans .env)"; exit 1; }
HERE=$(cd "$(dirname "$0")" && pwd)
export APP_ENV=testing APP_DEBUG=false APP_URL=http://127.0.0.1:8765
export APP_KEY=base64:$(head -c32 /dev/urandom | base64)
export DB_CONNECTION=sqlite DB_DATABASE=$WORK/e2e.sqlite
export CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LOG_CHANNEL=single
export CORS_ALLOWED_ORIGINS=http://localhost:9876
cd "$LARAVEL"
rm -f "$DB_DATABASE"; touch "$DB_DATABASE"
php artisan migrate --force >/dev/null
for s in RoleAndPermissionSeeder ParameterSeeder TaxeSeeder; do php artisan db:seed --class=$s --force >/dev/null; done
php artisan tinker --execute="require '$HERE/setup_test_agent.php'; \$q=\App\Models\Parameters\Quartier::create(['id'=>(string)\Illuminate\Support\Str::uuid(),'nom'=>'TEST_Q_AUTRE','code'=>'TEST-Q-AUT','slug'=>'test-q-aut','ordre_affichage'=>-1]);"
cd public
nohup php -S 127.0.0.1:8765 "$LARAVEL/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php" > "$WORK/server.log" 2>&1 &
echo $! > "$WORK/server.pid"
echo "Serveur jetable : http://127.0.0.1:8765 (pid $(cat "$WORK/server.pid"))"
