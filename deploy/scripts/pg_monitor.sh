#!/usr/bin/env bash
# Health check of the Foodsy PostgreSQL database, for foodsy-pgmonitor.timer (every 10 minutes) and for a quick look by hand.
# Read-only. Prints one line per check; exit 0 = all good, exit 1 = at least one FAIL (so `systemctl status
# foodsy-pgmonitor.service` and `journalctl -u foodsy-pgmonitor.service` show the problem).
# Thresholds (environment): FOODSY_BACKUP_MAX_HOURS=26, FOODSY_DISK_MIN_FREE_PCT=15, FOODSY_CONN_MAX_PCT=80,
# FOODSY_DB_MAX_MB=3000, FOODSY_LONG_TX_MINUTES=30, FOODSY_MAINTENANCE_MAX_HOURS=6.
# It also watches the release machinery: foodsy-release.timer must be enabled and active, and /srv/foodsy/MAINTENANCE
# (the pause switch of pull_release.sh) must not be forgotten. FOODSY_CHECK_TIMERS=0 turns this off (tests, rehearsals).
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"

BACKUP_MAX_HOURS="${FOODSY_BACKUP_MAX_HOURS:-26}"
DISK_MIN_FREE_PCT="${FOODSY_DISK_MIN_FREE_PCT:-15}"
CONN_MAX_PCT="${FOODSY_CONN_MAX_PCT:-80}"
DB_MAX_MB="${FOODSY_DB_MAX_MB:-3000}"
LONG_TX_MINUTES="${FOODSY_LONG_TX_MINUTES:-30}"
bad=0
ok()   { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; bad=1; }

if pg_exec pg_isready -U foodsy_admin -d foodsy >/dev/null 2>&1; then ok "pg_isready: accepting connections"; else fail "pg_isready: the database does not accept connections"; fi

if [[ "$(pg_sql -d foodsy -c 'select 1' 2>/dev/null)" == "1" ]]; then
  ok "query: select 1 on foodsy"
  size_mb="$(pg_sql -d foodsy -c "select round(pg_database_size('foodsy') / 1048576.0)")"
  if (( size_mb <= DB_MAX_MB )); then ok "size: ${size_mb} MB (max ${DB_MAX_MB})"; else fail "size: ${size_mb} MB above ${DB_MAX_MB}"; fi
  read -r used max <<< "$(pg_sql -d foodsy -F ' ' -c "select (select count(*) from pg_stat_activity), current_setting('max_connections')::int")"
  pct=$(( used * 100 / max ))
  if (( pct <= CONN_MAX_PCT )); then ok "connections: ${used}/${max}"; else fail "connections: ${used}/${max} (${pct}%)"; fi
  long="$(pg_sql -d foodsy -c "select count(*) from pg_stat_activity where xact_start < now() - interval '${LONG_TX_MINUTES} minutes' and state <> 'idle' and pid <> pg_backend_pid()")"
  if (( long == 0 )); then ok "transactions: none older than ${LONG_TX_MINUTES} minutes"; else fail "transactions: ${long} older than ${LONG_TX_MINUTES} minutes"; fi
  deadlocks="$(pg_sql -d foodsy -c "select deadlocks from pg_stat_database where datname = 'foodsy'")"
  ok "deadlocks since the statistics reset: ${deadlocks}"
else
  fail "query: select 1 on foodsy failed"
fi

free_pct="$(df -P "$DATA" 2>/dev/null | awk 'NR == 2 { gsub("%", "", $5); print 100 - $5 }')"
if [[ -n "$free_pct" ]]; then
  if (( free_pct >= DISK_MIN_FREE_PCT )); then ok "disk: ${free_pct}% free on the Volume"; else fail "disk: only ${free_pct}% free on the Volume"; fi
else
  fail "disk: cannot read the free space of $DATA"
fi

newest="$(find "$BACKUP_DIR" -maxdepth 1 -name 'foodsy-pg-*.dump' -printf '%T@ %p\n' 2>/dev/null | sort -rn | head -n 1 | cut -d' ' -f2-)"
if [[ -z "$newest" ]]; then
  fail "backup: no PostgreSQL dump found"
else
  age_h=$(( ( $(date +%s) - $(stat -c %Y "$newest") ) / 3600 ))
  if (( age_h <= BACKUP_MAX_HOURS )); then ok "backup: $(basename "$newest") is ${age_h} h old"; else fail "backup: the newest dump is ${age_h} h old (max ${BACKUP_MAX_HOURS})"; fi
  if ( cd "$BACKUP_DIR" && sha256_of -c "$(basename "$newest").sha256" >/dev/null 2>&1 ); then ok "backup: checksum matches"; else fail "backup: checksum of $(basename "$newest") does not match"; fi
fi

if [[ "${FOODSY_CHECK_TIMERS:-1}" == 1 ]]; then
  for unit in foodsy-release.timer foodsy-cron.timer foodsy-pgbackup.timer; do
    en="$("$SYSTEMCTL" is-enabled "$unit" 2>/dev/null || true)"
    ac="$("$SYSTEMCTL" is-active "$unit" 2>/dev/null || true)"
    if [[ "$en" == enabled && "$ac" == active ]]; then ok "timer: $unit enabled and active"
    else fail "timer: $unit is ${en:-not installed}/${ac:-unknown}: repair with deploy/scripts/install_release_units.sh --apply (release) or systemctl enable --now $unit"; fi
  done
  pause="${FOODSY_MAINTENANCE_FILE:-$ROOT/MAINTENANCE}"
  if [[ -e "$pause" ]]; then
    pause_h=$(( ( $(date +%s) - $(stat -c %Y "$pause") ) / 3600 ))
    if (( pause_h < ${FOODSY_MAINTENANCE_MAX_HOURS:-6} )); then ok "release paused by $pause (${pause_h} h)"; else fail "release paused by $pause for ${pause_h} h: forgotten? remove it to resume deploys"; fi
  fi
fi

exit "$bad"
