#!/usr/bin/env bash
# Compare deux bases du même serveur (ex. base d'origine et base restaurée) :
# liste des tables, nombre de lignes et somme de contrôle (CHECKSUM TABLE) de chaque table.
# Lecture seule. Code de sortie 0 = identiques, 1 = au moins un écart.
#
# Usage : CENSUS_MYSQL_CNF=… bash deploy/compare-db.sh <base_a> <base_b>
# À lancer application en maintenance (sinon les écritures en cours créent de faux écarts).

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib.sh
. "$HERE/lib.sh"

require_mysql_cnf
[ $# -eq 2 ] || die "usage : compare-db.sh <base_a> <base_b>"
A="$1"; B="$2"
check_db_name "$A"; check_db_name "$B"

tables() { sql_query '' "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"; }
TA="$(tables "$A")"; TB="$(tables "$B")"
ECARTS=0
if [ "$TA" != "$TB" ]; then
    log "ÉCART : listes de tables différentes"
    diff <(echo "$TA") <(echo "$TB") || true
    ECARTS=$((ECARTS + 1))
fi

N=0
for t in $TA; do
    echo "$TB" | grep -qx "$t" || continue
    N=$((N + 1))
    ca="$(sql_query "$A" "SELECT COUNT(*) FROM \`$t\`")"
    cb="$(sql_query "$B" "SELECT COUNT(*) FROM \`$t\`")"
    sa="$(sql_query "$A" "CHECKSUM TABLE \`$t\`" | awk '{print $2}')"
    sb="$(sql_query "$B" "CHECKSUM TABLE \`$t\`" | awk '{print $2}')"
    if [ "$ca" != "$cb" ] || [ "$sa" != "$sb" ]; then
        log "ÉCART $t : lignes $ca / $cb ; somme $sa / $sb"
        ECARTS=$((ECARTS + 1))
    fi
done

if [ "$ECARTS" -eq 0 ]; then
    log "IDENTIQUES : $N tables comparées (lignes + CHECKSUM TABLE), $A = $B"
else
    log "DIFFÉRENTES : $ECARTS écart(s) sur $N tables comparées"
    exit 1
fi
