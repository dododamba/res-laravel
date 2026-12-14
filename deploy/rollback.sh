#!/usr/bin/env bash
# Retour à la version précédente du CODE (exécuté par l'exploitant, sur le serveur).
#
# Usage :
#   CENSUS_BASE=/var/www/census CENSUS_RELOAD_CMD='sudo systemctl reload php8.4-fpm' \
#   bash rollback.sh [<dossier de version>]
# Sans argument : revient à la version notée dans $CENSUS_BASE/previous_release.
#
# Ce script ne touche PAS à la base de données. Les migrations de la RC 1.0 sont additives :
# l'ancienne version du code n'a pas été testée contre le nouveau schéma (NON VÉRIFIÉ). Selon le
# cas (voir PROJECT_STABILIZATION/production/ROLLBACK.md) :
#   - aucune donnée saisie depuis le déploiement : restaurer la sauvegarde préalable ;
#   - données saisies depuis le déploiement : NE PAS restaurer sans décision humaine
#     (les saisies postérieures à la sauvegarde seraient perdues).
# Il ne supprime aucune version : le ménage de releases/ est manuel.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$HERE/lib.sh"

: "${CENSUS_BASE:?CENSUS_BASE non défini}"
PHP="${CENSUS_PHP:-php}"
CURRENT="$CENSUS_BASE/current"
TARGET="${1:-}"
if [ -z "$TARGET" ]; then
    [ -f "$CENSUS_BASE/previous_release" ] || die "aucune version précédente connue : préciser le dossier de version"
    TARGET="$(cat "$CENSUS_BASE/previous_release")"
fi
[ -f "$TARGET/artisan" ] || die "version cible invalide (artisan absent) : $TARGET"
ACTUELLE="$(readlink -f "$CURRENT")"
[ "$ACTUELLE" != "$(readlink -f "$TARGET")" ] || die "la version cible est déjà en service"

log "1. Mise en maintenance"
( cd "$CURRENT" && "$PHP" artisan down --retry=60 --no-ansi )

log "2. Bascule de « current » vers $TARGET"
ln -s "$TARGET" "$CENSUS_BASE/current.new"
mv -T "$CENSUS_BASE/current.new" "$CURRENT"
echo "$ACTUELLE" > "$CENSUS_BASE/previous_release"

log "3. Caches de la version rétablie (reconstruits avec le .env partagé actuel)"
(
    cd "$TARGET"
    "$PHP" artisan config:cache --no-ansi
    "$PHP" artisan route:cache --no-ansi
    "$PHP" artisan view:cache --no-ansi
)

log "4. Rechargement de PHP-FPM"
if [ -n "${CENSUS_RELOAD_CMD:-}" ]; then
    bash -c "$CENSUS_RELOAD_CMD"
else
    log "   CENSUS_RELOAD_CMD vide : recharger PHP-FPM à la main"
fi

log "Version en service : $TARGET (l'application reste EN MAINTENANCE)."
log "Vérifier l'état de la base (php artisan migrate:status), décider du sort du schéma selon"
log "ROLLBACK.md, puis remettre en service : cd $CURRENT && $PHP artisan up"
