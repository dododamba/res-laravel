#!/usr/bin/env bash
# Sauvegarde de la base (mysqldump --single-transaction) et des fichiers téléversés.
#
# Usage (sur le serveur, par l'exploitant) :
#   CENSUS_MYSQL_CNF=/etc/census/backup.cnf CENSUS_DB_NAME=<base> \
#   CENSUS_APP_DIR=/var/www/census/current CENSUS_BACKUP_DIR=/var/backups/census \
#   bash deploy/backup.sh
#
# Variables :
#   CENSUS_MYSQL_CNF   fichier d'options MySQL ([client] user/password/host|socket), droits 600,
#                      présent uniquement sur le serveur. Jamais de mot de passe en argument.
#   CENSUS_DB_NAME     nom de la base à sauvegarder.
#   CENSUS_BACKUP_DIR  dossier de destination (hors de l'arborescence web), créé en 700.
#   CENSUS_APP_DIR     racine de l'application (contient storage/app et public/uploads).
#                      Vide = fichiers non sauvegardés (base seule).
#
# Produit dans CENSUS_BACKUP_DIR/<horodatage>/ :
#   db_<base>.sql.gz        export complet (structure + données, routines, déclencheurs)
#   files.tar.gz            storage/app et public/uploads (pièces jointes, avatars)
#   SHA256SUMS              empreintes des deux archives
#   MANIFEST.txt            date, base, version serveur, nombre de tables, lignes par table
# Lecture seule sur la base. Sort en erreur (code ≠ 0) au moindre échec : ne pas poursuivre
# un déploiement si ce script échoue.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$HERE/lib.sh"

need gzip; need sha256sum; need tar
require_mysql_cnf
: "${CENSUS_DB_NAME:?CENSUS_DB_NAME non défini}"
: "${CENSUS_BACKUP_DIR:?CENSUS_BACKUP_DIR non défini}"
check_db_name "$CENSUS_DB_NAME"

TS="$(date '+%Y%m%d_%H%M%S')"
DEST="$CENSUS_BACKUP_DIR/$TS"
mkdir -p "$DEST"
chmod 700 "$CENSUS_BACKUP_DIR" "$DEST"

DUMP="$DEST/db_${CENSUS_DB_NAME}.sql.gz"
log "Export de la base $CENSUS_DB_NAME -> $DUMP"
"$(sql_dump)" --defaults-extra-file="$CENSUS_MYSQL_CNF" \
    --single-transaction --quick --routines --triggers --hex-blob \
    --no-tablespaces --default-character-set=utf8mb4 \
    "$CENSUS_DB_NAME" | gzip -9 > "$DUMP"
gzip -t "$DUMP" || die "archive SQL corrompue : $DUMP"
# Un export complet se termine par « -- Dump completed » : son absence = export tronqué.
gzip -dc "$DUMP" | tail -n 5 | grep -q 'Dump completed' || die "export incomplet (marqueur de fin absent)"

FILES=""
if [ -n "${CENSUS_APP_DIR:-}" ]; then
    [ -d "$CENSUS_APP_DIR" ] || die "CENSUS_APP_DIR introuvable : $CENSUS_APP_DIR"
    FILES="$DEST/files.tar.gz"
    PATHS=()
    [ -e "$CENSUS_APP_DIR/storage/app" ] && PATHS+=("storage/app")
    [ -e "$CENSUS_APP_DIR/public/uploads" ] && PATHS+=("public/uploads")
    [ "${#PATHS[@]}" -gt 0 ] || die "ni storage/app ni public/uploads dans $CENSUS_APP_DIR"
    log "Archive des fichiers (${PATHS[*]}) -> $FILES"
    # -h : suit les liens symboliques (storage/ et public/uploads sont des liens vers shared/).
    tar -C "$CENSUS_APP_DIR" -chzf "$FILES" "${PATHS[@]}"
    gzip -t "$FILES" || die "archive de fichiers corrompue : $FILES"
else
    log "CENSUS_APP_DIR vide : fichiers NON sauvegardés (base seule)"
fi

( cd "$DEST" && sha256sum -- *.gz > SHA256SUMS )

{
    echo "date=$TS"
    echo "base=$CENSUS_DB_NAME"
    echo "serveur=$(sql_query '' 'SELECT VERSION()')"
    echo "tables=$(sql_query '' "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$CENSUS_DB_NAME' AND TABLE_TYPE='BASE TABLE'")"
    echo "derniere_migration=$(sql_query "$CENSUS_DB_NAME" 'SELECT migration FROM migrations ORDER BY id DESC LIMIT 1' 2>/dev/null || echo inconnue)"
    echo "# lignes par table (COUNT exact au moment du manifeste)"
    for t in $(sql_query '' "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$CENSUS_DB_NAME' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"); do
        echo "$t=$(sql_query "$CENSUS_DB_NAME" "SELECT COUNT(*) FROM \`$t\`")"
    done
} > "$DEST/MANIFEST.txt"

log "Sauvegarde terminée : $DEST"
( cd "$DEST" && ls -l )
log "Étape suivante OBLIGATOIRE : tester la restauration sur une base isolée (deploy/restore.sh, deploy/compare-db.sh)."
log "Copier ce dossier hors du serveur (une sauvegarde restée sur le même disque ne protège pas d'une panne de disque)."
echo "$DEST"
