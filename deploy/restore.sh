#!/usr/bin/env bash
# Restauration d'une sauvegarde produite par deploy/backup.sh.
#
# Usage :
#   CENSUS_MYSQL_CNF=/etc/census/restore.cnf \
#   bash deploy/restore.sh <dossier_de_sauvegarde> <base_cible> [--files-into <dossier>]
#
# Garde-fous :
#   - vérifie les empreintes SHA256SUMS avant toute écriture ;
#   - la base cible doit EXISTER et être VIDE (0 table). Le script ne supprime jamais rien :
#     pour restaurer à la place d'une base existante, restaurer d'abord dans une base neuve,
#     la contrôler (deploy/compare-db.sh, MANIFEST.txt), puis faire pointer DB_DATABASE dessus
#     (voir PROJECT_STABILIZATION/production/BACKUP_RESTORE.md) ;
#   - --files-into : extrait files.tar.gz dans un dossier qui doit être vide ou absent
#     (jamais directement par-dessus l'application en service).
# Le compte MySQL utilisé doit avoir les droits d'écriture sur la base cible uniquement.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$HERE/lib.sh"

need gzip; need sha256sum; need tar
require_mysql_cnf
[ $# -ge 2 ] || die "usage : restore.sh <dossier_de_sauvegarde> <base_cible> [--files-into <dossier>]"
SRC="$1"; TARGET="$2"; shift 2
FILES_INTO=""
while [ $# -gt 0 ]; do
    case "$1" in
        --files-into) FILES_INTO="${2:?--files-into exige un dossier}"; shift 2 ;;
        *) die "option inconnue : $1" ;;
    esac
done
check_db_name "$TARGET"
[ -d "$SRC" ] || die "dossier de sauvegarde introuvable : $SRC"
[ -f "$SRC/SHA256SUMS" ] || die "SHA256SUMS absent de $SRC"

log "Vérification des empreintes"
( cd "$SRC" && sha256sum --check --strict SHA256SUMS ) || die "empreinte incorrecte : sauvegarde altérée ou incomplète"

shopt -s nullglob
DUMPS=("$SRC"/db_*.sql.gz)
[ "${#DUMPS[@]}" -eq 1 ] || die "attendu exactement un fichier db_*.sql.gz dans $SRC (trouvé : ${#DUMPS[@]})"
DUMP="${DUMPS[0]}"

EXISTS="$(sql_query '' "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$TARGET'")"
[ "$EXISTS" = "1" ] || die "la base cible '$TARGET' n'existe pas (la créer vide : CREATE DATABASE … CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci)"
NB="$(sql_query '' "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$TARGET'")"
[ "$NB" = "0" ] || die "la base cible '$TARGET' contient déjà $NB table(s) : restauration refusée (aucune donnée n'est écrasée par ce script)"

log "Restauration de $(basename "$DUMP") dans $TARGET"
gzip -dc "$DUMP" | "$(sql_client)" --defaults-extra-file="$CENSUS_MYSQL_CNF" --default-character-set=utf8mb4 "$TARGET"

NB="$(sql_query '' "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$TARGET' AND TABLE_TYPE='BASE TABLE'")"
log "Tables restaurées : $NB"
if [ -f "$SRC/MANIFEST.txt" ]; then
    ATTENDU="$(sed -n 's/^tables=//p' "$SRC/MANIFEST.txt")"
    [ "$NB" = "$ATTENDU" ] || die "nombre de tables ($NB) différent du manifeste ($ATTENDU)"
    ECARTS=0
    while IFS='=' read -r table lignes; do
        case "$table" in ''|\#*|date|base|serveur|tables|derniere_migration) continue ;; esac
        reel="$(sql_query "$TARGET" "SELECT COUNT(*) FROM \`$table\`")"
        if [ "$reel" != "$lignes" ]; then
            log "ÉCART $table : manifeste=$lignes restauré=$reel"
            ECARTS=$((ECARTS + 1))
        fi
    done < "$SRC/MANIFEST.txt"
    # Un écart est possible sans erreur si des écritures ont eu lieu entre l'export et le
    # manifeste (application non mise en maintenance) : à examiner, jamais à ignorer.
    [ "$ECARTS" -eq 0 ] && log "Nombre de lignes par table : identique au manifeste" \
        || die "$ECARTS table(s) avec un nombre de lignes différent du manifeste"
fi

if [ -n "$FILES_INTO" ]; then
    [ -f "$SRC/files.tar.gz" ] || die "files.tar.gz absent de $SRC"
    if [ -d "$FILES_INTO" ] && [ -n "$(ls -A "$FILES_INTO")" ]; then
        die "le dossier $FILES_INTO n'est pas vide : extraction refusée"
    fi
    mkdir -p "$FILES_INTO"
    log "Extraction des fichiers dans $FILES_INTO"
    tar -C "$FILES_INTO" -xzf "$SRC/files.tar.gz"
fi

log "Restauration terminée dans la base $TARGET"
