#!/usr/bin/env bash
# Déploiement d'une version sur le serveur (exécuté PAR L'EXPLOITANT, sur le serveur).
# Jamais lancé par les agents du programme de stabilisation : aucune exécution réelle n'a eu lieu
# en dehors d'une répétition sur copie jetable (voir PROJECT_STABILIZATION/reports/12_devops.md).
#
# Usage :
#   CENSUS_BASE=/var/www/census CENSUS_MYSQL_CNF=/etc/census/backup.cnf CENSUS_DB_NAME=<base> \
#   CENSUS_BACKUP_DIR=/var/backups/census CENSUS_RELOAD_CMD='sudo systemctl reload php8.4-fpm' \
#   bash deploy.sh /chemin/census-<version>.tar.gz
#
# L'archive est produite sur le poste de build par :
#   git archive --format=tar.gz -o census-<sha>.tar.gz <sha-ou-étiquette>
#
# Arborescence gérée (créée au premier passage) :
#   $CENSUS_BASE/releases/<horodatage>/   code d'une version (jamais modifié après coup)
#   $CENSUS_BASE/shared/.env              configuration et secrets (droits 640, hors dépôt)
#   $CENSUS_BASE/shared/storage/          storage/ partagé entre versions (pièces jointes, journaux)
#   $CENSUS_BASE/shared/uploads/          public/uploads partagé (avatars)
#   $CENSUS_BASE/current -> releases/<horodatage>   (racine web = current/public)
#
# Variables :
#   CENSUS_BASE         racine de l'arborescence ci-dessus (obligatoire)
#   CENSUS_MYSQL_CNF, CENSUS_DB_NAME, CENSUS_BACKUP_DIR   pour la sauvegarde préalable (backup.sh)
#   CENSUS_SKIP_BACKUP=1   uniquement pour la toute première installation (base vide)
#   CENSUS_RELOAD_CMD   commande de rechargement de PHP (vide = à faire à la main : OPcache) ;
#                       Apache + PHP-FPM : « systemctl reload php8.x-fpm » ; module PHP : « systemctl reload apache2 »
#   CENSUS_PHP          binaire PHP (défaut : php) ; CENSUS_COMPOSER (défaut : composer)
#
# Ordre : extraction, dépendances, contrôle de configuration (service intact) ; puis maintenance,
# sauvegarde, migrations, caches, bascule, remise en service. Le script s'arrête à la première
# erreur et indique l'état du service. Après la bascule : deploy/rollback.sh (voir ROLLBACK.md).

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$HERE/lib.sh"
umask 027

[ $# -eq 1 ] || die "usage : deploy.sh <archive.tar.gz>"
ARCHIVE="$1"
[ -f "$ARCHIVE" ] || die "archive introuvable : $ARCHIVE"
: "${CENSUS_BASE:?CENSUS_BASE non défini}"
PHP="${CENSUS_PHP:-php}"
COMPOSER="${CENSUS_COMPOSER:-composer}"
need "$PHP"; need "$COMPOSER"; need tar

EN_MAINTENANCE=0
BASCULE=0
# En cas d'arrêt sur erreur : dire clairement dans quel état se trouve le service.
on_exit() {
    local code=$?
    [ "$code" -eq 0 ] && return
    if [ "$BASCULE" = "1" ]; then
        log "ÉCHEC après la bascule : la NOUVELLE version est en place. Voir ROLLBACK.md (deploy/rollback.sh)."
    elif [ "$EN_MAINTENANCE" = "1" ]; then
        log "ÉCHEC avant la bascule : l'ANCIENNE version est toujours en place, EN MAINTENANCE."
        log "Si aucune migration n'a été appliquée (php artisan migrate:status) : cd $CENSUS_BASE/current && php artisan up"
        log "Si des migrations ont été appliquées : voir ROLLBACK.md avant de remettre en service."
    else
        log "ÉCHEC avant la mise en maintenance : le service n'a pas été touché."
    fi
}
trap on_exit EXIT

SHARED="$CENSUS_BASE/shared"
TS="$(date '+%Y%m%d_%H%M%S')"
REL="$CENSUS_BASE/releases/$TS"
CURRENT="$CENSUS_BASE/current"

log "0. Préparation de l'arborescence partagée"
mkdir -p "$CENSUS_BASE/releases" "$SHARED/uploads/avatars" \
    "$SHARED/storage/app/public" "$SHARED/storage/app/private" \
    "$SHARED/storage/framework/cache/data" "$SHARED/storage/framework/sessions" \
    "$SHARED/storage/framework/views" "$SHARED/storage/logs"
[ -f "$SHARED/.env" ] || die "$SHARED/.env absent : le créer à partir de deploy/env.production.example (droits 640), puis relancer"

log "1. Extraction de l'archive dans $REL"
mkdir -p "$REL"
tar -C "$REL" -xzf "$ARCHIVE"
[ -f "$REL/artisan" ] || die "archive inattendue : artisan absent à la racine"

log "2. Liens vers la configuration et les données partagées"
# Le dossier storage/ de l'archive ne contient que des .gitignore ; il est remplacé par le lien.
mv "$REL/storage" "$REL/storage.dist"
ln -s "$SHARED/storage" "$REL/storage"
if [ -e "$REL/public/uploads" ]; then mv "$REL/public/uploads" "$REL/public/uploads.dist"; fi
ln -s "$SHARED/uploads" "$REL/public/uploads"
ln -s "$SHARED/.env" "$REL/.env"

log "3. Dépendances PHP (sans paquets de développement, versions de composer.lock)"
( cd "$REL" && "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --no-progress )

log "4. Contrôle de la configuration de production"
( cd "$REL" && "$PHP" deploy/check-production-config.php ) || die "configuration de production non conforme (voir les lignes KO)"

log "5. Mise en maintenance de la version en service (avant la sauvegarde : aucune écriture ne lui échappe)"
if [ -e "$CURRENT/artisan" ]; then ( cd "$CURRENT" && "$PHP" artisan down --retry=60 --no-ansi ) ; EN_MAINTENANCE=1 ; fi

log "6. Sauvegarde préalable"
if [ "${CENSUS_SKIP_BACKUP:-0}" = "1" ]; then
    log "   CENSUS_SKIP_BACKUP=1 : AUCUNE sauvegarde (réservé à la première installation sur base vide)"
else
    CENSUS_APP_DIR="${CURRENT}" ; [ -e "$CURRENT" ] || CENSUS_APP_DIR=""
    CENSUS_APP_DIR="$CENSUS_APP_DIR" bash "$HERE/backup.sh" || die "sauvegarde en échec : déploiement interrompu"
fi

log "7. Migrations, caches, lien de stockage (dans la nouvelle version)"
(
    cd "$REL"
    "$PHP" artisan migrate:status --no-ansi || true
    "$PHP" artisan migrate --force --no-ansi
    "$PHP" artisan config:cache --no-ansi
    "$PHP" artisan route:cache --no-ansi
    "$PHP" artisan view:cache --no-ansi
    [ -L public/storage ] || "$PHP" artisan storage:link --no-ansi
)

log "8. Bascule du lien « current » (atomique)"
PREVIOUS=""
if [ -L "$CURRENT" ]; then PREVIOUS="$(readlink -f "$CURRENT")"; fi
ln -s "$REL" "$CENSUS_BASE/current.new"
mv -T "$CENSUS_BASE/current.new" "$CURRENT"
BASCULE=1
if [ -n "$PREVIOUS" ]; then echo "$PREVIOUS" > "$CENSUS_BASE/previous_release"; fi

log "9. Rechargement de PHP-FPM (OPcache) et remise en service"
if [ -n "${CENSUS_RELOAD_CMD:-}" ]; then
    bash -c "$CENSUS_RELOAD_CMD"
else
    log "   CENSUS_RELOAD_CMD vide : recharger PHP-FPM à la main AVANT de poursuivre"
fi
( cd "$REL" && "$PHP" artisan up --no-ansi )

log "Déploiement terminé : $REL (précédente : ${PREVIOUS:-aucune})"
log "Faire maintenant les vérifications de LAUNCH_CHECKLIST.md (section « après déploiement »)."
