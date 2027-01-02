#!/usr/bin/env bash
# Proves that a PostgreSQL backup can be restored: restores it into a SCRATCH database of the running `pg` container
# (never into `foodsy`), counts the rows of every table, optionally compares with the live database, drops the scratch.
#   pg_restore_check.sh                 the newest foodsy-pg-*.dump
#   pg_restore_check.sh FILE            that dump
#   pg_restore_check.sh --compare-live  also compare the row counts with the live database (use right after a backup)
# The restore keeps the owners, as pg_restore_live.sh does, and fails if a view of the AI agent ends up under a role that row-level security does
# not stop. Nobody but the superuser can connect to the scratch database: it holds a full copy of the data.
# The checksum of the dump is verified first. Exit 0 only if the restore ran without error and every table has rows
# (`migrations` at least) and, with --compare-live, the counts are equal. The live database is only read.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"

compare=0
file=""
for arg in "$@"; do
  case "$arg" in
    --compare-live) compare=1 ;;
    -*) die "usage: $0 [FILE] [--compare-live]" ;;
    *) file="$arg" ;;
  esac
done
if [[ -z "$file" ]]; then
  file="$(find "$BACKUP_DIR" -maxdepth 1 -name 'foodsy-pg-*.dump' -printf '%T@ %p\n' | sort -rn | head -n 1 | cut -d' ' -f2-)"
fi
[[ -n "$file" && -f "$file" ]] || die "no PostgreSQL dump found in $BACKUP_DIR"

[[ -f "$file.sha256" ]] || die "$file.sha256 is missing"
( cd "$(dirname "$file")" && sha256_of -c "$(basename "$file").sha256" >/dev/null ) || die "the checksum of $(basename "$file") does not match"

scratch="foodsy_restore_check"
trap 'pg_sql -d postgres -c "DROP DATABASE IF EXISTS $scratch" >/dev/null 2>&1 || true' EXIT
pg_sql -d postgres -c "DROP DATABASE IF EXISTS $scratch" >/dev/null
pg_sql -d postgres -c "CREATE DATABASE $scratch TEMPLATE template0 ENCODING 'UTF8' LC_COLLATE 'en_US.utf8' LC_CTYPE 'en_US.utf8'" >/dev/null
pg_sql -d postgres -c "REVOKE ALL ON DATABASE $scratch FROM PUBLIC" >/dev/null
pg_sql -d "$scratch" -c 'CREATE EXTENSION IF NOT EXISTS citext' >/dev/null

log "restoring $(basename "$file") into the scratch database $scratch"
pg_exec pg_restore -U foodsy_admin -d "$scratch" --exit-on-error < "$file"

counts_sql="select string_agg(format('select %L as t, count(*) as n from %I.%I', table_name, table_schema, table_name), ' union all ' order by table_name) from information_schema.tables where table_schema = 'public' and table_type = 'BASE TABLE'"
counts() {
  local db="$1" query
  query="$(pg_sql -d "$db" -c "$counts_sql")"
  pg_sql -d "$db" -F ' ' -c "select t || ' ' || n from ($query) x order by t"
}

restored="$(counts "$scratch")"
tables="$(printf '%s\n' "$restored" | wc -l | tr -d ' ')"
rows="$(printf '%s\n' "$restored" | awk '{s += $2} END {print s}')"
log "restored: $tables tables, $rows rows"
(( tables >= 20 )) || die "the restored database has only $tables tables"
grep -q '^migrations [1-9]' <<< "$restored" || die "the restored database has no applied migrations"

holes="$(agent_owner_holes "$scratch")"
[[ -z "$holes" ]] || die "the restored views of the AI agent would ignore row-level security: $holes"
log "the views of the AI agent kept their own roles"

if (( compare )); then
  live="$(counts foodsy)"
  if [[ "$live" != "$restored" ]]; then
    diff <(printf '%s\n' "$live") <(printf '%s\n' "$restored") >&2 || true
    die "the row counts of the restore differ from the live database"
  fi
  log "the row counts are identical to the live database"
fi
log "restore check ok"
