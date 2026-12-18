#!/usr/bin/env bash
# Removes MySQL from the VM for good, after the owner has decided so (.claude/plans/PIANO_POSTGRES.md).
#   decommission_mysql.sh                list what would be removed and how much space it frees; removes nothing
#   decommission_mysql.sh --apply --owner-authorized=DELETE-MYSQL-FOODSY
# Refuses unless: the application has run on PostgreSQL for at least FOODSY_MIN_STABLE_DAYS (7) days, a PostgreSQL backup
# younger than 26 h passes its restore check, and pg_monitor.sh is green. Before deleting it takes one FINAL MySQL dump
# (foodsy-mysql-FINAL-<UTC>.sql.gz, with checksum) and KEEPS every dump in backups/: only the MySQL container, its data
# directory and the MySQL images are removed. Order: dump, stop and remove the container, remove the images, remove the data.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"
SCRIPTS="${FOODSY_SCRIPTS_DIR:-$HERE}"

apply=0
case "${1:-}" in
  "") ;;
  --apply) [[ "${2:-}" == "--owner-authorized=DELETE-MYSQL-FOODSY" && $# -eq 2 ]] || die "--apply needs --owner-authorized=DELETE-MYSQL-FOODSY (the owner's explicit decision)"; apply=1 ;;
  *) die "usage: $0 [--apply --owner-authorized=DELETE-MYSQL-FOODSY]" ;;
esac

container="${PROJECT}-db-1"
echo "== what would be removed =="
echo "container: $(docker ps -a --filter "name=^${container}\$" --format '{{.Names}} ({{.Image}}, {{.Status}})')"
echo "data dir:  $DATA/mysql ($(du -sh "$DATA/mysql" 2>/dev/null | cut -f1))"
echo "images:"
docker images --format '{{.Repository}}:{{.Tag}} {{.ID}} {{.Size}}' | grep -E '^mysql:' | sed 's/^/  /' || true
echo "== kept: backups =="
find "$BACKUP_DIR" -maxdepth 1 -type f -printf '  %s bytes  %f\n' 2>/dev/null | sort -k3 || true
(( apply )) || { echo "(nothing removed: add --apply --owner-authorized=DELETE-MYSQL-FOODSY after the owner's decision)"; exit 0; }

# ---- conditions ------------------------------------------------------------------------------------------------------
[[ "$(read_var "$ENV_FILE" DB_CONNECTION)" == "pgsql" ]] || die "the application is not on PostgreSQL"
switched_at="$(state_get switched_at)"
[[ -n "$switched_at" ]] || die "no switch recorded in $STATE_FILE"
min_days="${FOODSY_MIN_STABLE_DAYS:-7}"
age_days=$(( ( $(date +%s) - $(date -u -d "$switched_at" +%s) ) / 86400 ))
(( age_days >= min_days )) || die "the application has been on PostgreSQL for $age_days days, the minimum is $min_days"
"$SCRIPTS/pg_monitor.sh" >/dev/null || die "pg_monitor.sh is not green: fix that first"
"$SCRIPTS/pg_backup.sh"
"$SCRIPTS/pg_restore_check.sh" --compare-live || die "the PostgreSQL restore check failed: MySQL is NOT removed"
take_release_lock

# ---- removal ---------------------------------------------------------------------------------------------------------
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
log "final MySQL dump"
"$SCRIPTS/mysql_backup.sh"
newest="$(find "$BACKUP_DIR" -maxdepth 1 -name 'foodsy-2*.sql.gz' -printf '%T@ %f\n' | sort -rn | head -n 1 | cut -d' ' -f2)"
cp -p "$BACKUP_DIR/$newest" "$BACKUP_DIR/foodsy-mysql-FINAL-$stamp.sql.gz"
( cd "$BACKUP_DIR" && sha256_of "foodsy-mysql-FINAL-$stamp.sql.gz" > "foodsy-mysql-FINAL-$stamp.sql.gz.sha256" )
log "kept: $BACKUP_DIR/foodsy-mysql-FINAL-$stamp.sql.gz"

log "stopping and removing the MySQL container"
docker stop "$container"
docker rm "$container"
mapfile -t images < <(docker images --format '{{.Repository}}:{{.Tag}} {{.ID}}' | awk '$1 ~ /^mysql:/ {print $2}' | sort -u)
for id in "${images[@]}"; do docker image rm "$id" || log "WARNING: image $id is still in use"; done
log "removing $DATA/mysql"
rm -rf --one-file-system -- "${DATA:?}/mysql"
state_set mysql_removed_at "$(date -u +%FT%TZ)"
log "MySQL is gone. The compose still lists the service db: ship the release whose compose no longer has it before the next deploy."
df -h "$DATA"
