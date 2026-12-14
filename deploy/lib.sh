#!/usr/bin/env bash
# Fonctions communes des scripts de deploy/ (sourcé, jamais exécuté seul).
# Aucun identifiant ici : les accès à la base sont lus dans un fichier d'options MySQL
# présent UNIQUEMENT sur le serveur (CENSUS_MYSQL_CNF, droits 600), jamais dans le dépôt.

set -euo pipefail
umask 077

log()  { printf '[%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }
die()  { printf '[%s] ERREUR : %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; exit 1; }
need() { command -v "$1" >/dev/null 2>&1 || die "commande absente : $1"; }

# Vérifie le fichier d'options MySQL (section [client] : user, password, host ou socket).
require_mysql_cnf() {
    [ -n "${CENSUS_MYSQL_CNF:-}" ] || die "CENSUS_MYSQL_CNF non défini (fichier d'options MySQL, hors dépôt, droits 600)"
    [ -r "$CENSUS_MYSQL_CNF" ] || die "CENSUS_MYSQL_CNF illisible : $CENSUS_MYSQL_CNF"
    local mode
    mode=$(stat -c '%a' "$CENSUS_MYSQL_CNF")
    case "$mode" in
        600|400) ;;
        *) die "droits de $CENSUS_MYSQL_CNF = $mode ; attendu 600 (chmod 600)" ;;
    esac
}

# Client SQL et outil d'export : binaires MariaDB si présents, sinon MySQL.
sql_client() { if command -v mariadb >/dev/null 2>&1; then echo mariadb; else echo mysql; fi; }
sql_dump()   { if command -v mariadb-dump >/dev/null 2>&1; then echo mariadb-dump; else echo mysqldump; fi; }

# Exécute une requête et renvoie le résultat brut (sans en-tête).
sql_query() { # $1 = base (ou ''), $2 = requête
    "$(sql_client)" --defaults-extra-file="$CENSUS_MYSQL_CNF" --batch --skip-column-names ${1:+"$1"} -e "$2"
}

# Un nom de base ne contient que lettres, chiffres et « _ » (il est inséré dans des requêtes).
check_db_name() {
    case "$1" in
        ''|*[!A-Za-z0-9_]*) die "nom de base invalide : '$1'" ;;
    esac
}
