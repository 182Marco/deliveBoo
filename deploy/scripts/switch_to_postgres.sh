#!/usr/bin/env bash
# Moves Foodsy from MySQL 8.4 to PostgreSQL 16 on the VM (.claude/plans/PIANO_POSTGRES.md, deploy/README.md).
#   switch_to_postgres.sh status            where the migration is (reads only)
#   switch_to_postgres.sh rehearse          the whole copy into a SCRATCH PostgreSQL database, from the LIVE MySQL, with the
#                                           application still running: schema, copy, row-by-row verification, timings.
#                                           Changes nothing the application uses; drops the scratch database at the end.
#   switch_to_postgres.sh apply --yes-switch  THE SWITCH: stops the application, copies and verifies, flips the application
#                                           to PostgreSQL, checks it, takes the first PostgreSQL backup and proves it can be
#                                           restored. Any failure after the application is stopped puts everything back on MySQL
#                                           (MySQL is only read, never changed, so the way back is always open).
# Requires: the release with `foodsy:db:copy` is deployed (MySQL still the database); pg.env (600) and
# $DATA/postgres exist; a good `rehearse` in the last 7 days. Never deletes anything. Takes the release lock for its whole run.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"
SCRIPTS="${FOODSY_SCRIPTS_DIR:-$HERE}"
REHEARSAL_DB="foodsy_rehearsal"
REHEARSAL_MAX_AGE_DAYS=7

mode="${1:-}"
yes=0
[[ "${2:-}" == "--yes-switch" ]] && yes=1
case "$mode" in status | rehearse) [[ $# -le 1 ]] || die "usage: $0 status | rehearse | apply --yes-switch" ;; apply) ;; *) die "usage: $0 status | rehearse | apply --yes-switch" ;; esac

if [[ "$mode" == status ]]; then
  current="$(read_var "$ENV_FILE" DB_CONNECTION)"
  last="$(state_get rehearsal_at)"
  switched="$(state_get switched_at)"
  echo "database in use:     ${current:-mysql (default)}"
  echo "last rehearsal:      ${last:-never} ($(state_get rehearsal_seconds)s, $(state_get rehearsal_rows) rows)"
  echo "switched at:         ${switched:-not switched}"
  exit 0
fi

# ---- common checks (nothing is changed here) -------------------------------------------------------------------------
[[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE not found"
need_private "$ENV_FILE"
need_private "$DB_ENV"
need_private "$PG_ENV"
[[ -d "$DATA/postgres" ]] || die "$DATA/postgres does not exist: run prepare_dirs.sh --apply"
pg_admin_pw="$(read_var "$PG_ENV" POSTGRES_PASSWORD)"
pg_app_pw="$(read_var "$PG_ENV" FOODSY_APP_PASSWORD)"
[[ "$(read_var "$PG_ENV" POSTGRES_USER)" == "foodsy_admin" ]] || die "POSTGRES_USER must be foodsy_admin in $PG_ENV"
(( ${#pg_admin_pw} >= 24 && ${#pg_app_pw} >= 24 )) || die "the PostgreSQL passwords in $PG_ENV must be at least 24 characters"
[[ "$pg_admin_pw" != "$pg_app_pw" ]] || die "the PostgreSQL admin and application passwords must differ"
[[ "$(read_var "$ENV_FILE" DB_CONNECTION)" != "pgsql" ]] || die "the application already uses PostgreSQL (see: $0 status)"

mysql_kb="$(du -sk "$DATA/mysql" | cut -f1)"
free_kb="$(df -Pk "$DATA" | awk 'NR == 2 { print $4 }')"
(( free_kb > mysql_kb * 3 )) || die "not enough free space on the Volume: ${free_kb} KB free, need 3 x the MySQL data (${mysql_kb} KB)"

take_release_lock
commands="$(compose exec -T app php artisan list --raw 2>/dev/null || true)"
grep -q '^foodsy:db:copy' <<< "$commands" || die "the running application has no foodsy:db:copy: deploy the release that contains it first"

# the passwords reach containers through the environment of `docker`, never through its arguments
export COPY_PGSQL_PASSWORD="$pg_app_pw"
run_app() { compose_pg run --rm --no-deps -T -e COPY_PGSQL_PASSWORD "$@"; }
start_pg() {
  compose_pg up -d --no-deps --wait pg
  [[ "$(pg_sql -d postgres -c "select count(*) from pg_database where datname = 'foodsy'")" == "1" ]] || die "the database foodsy does not exist in the PostgreSQL container (the init script did not run: is $DATA/postgres empty?)"
}

# ---- rehearse --------------------------------------------------------------------------------------------------------
if [[ "$mode" == rehearse ]]; then
  started=$SECONDS
  log "1/5 verified MySQL backup"
  "$SCRIPTS/mysql_backup.sh"
  log "2/5 PostgreSQL up"
  start_pg
  log "3/5 scratch database $REHEARSAL_DB and schema"
  pg_sql -d postgres -c "DROP DATABASE IF EXISTS $REHEARSAL_DB" >/dev/null
  pg_sql -d postgres -c "CREATE DATABASE $REHEARSAL_DB OWNER foodsy ENCODING 'UTF8' TEMPLATE template0 LC_COLLATE 'en_US.utf8' LC_CTYPE 'en_US.utf8'" >/dev/null
  pg_sql -d "$REHEARSAL_DB" -c 'CREATE EXTENSION IF NOT EXISTS citext' >/dev/null
  trap 'pg_sql -d postgres -c "DROP DATABASE IF EXISTS '"$REHEARSAL_DB"'" >/dev/null 2>&1 || true' EXIT
  run_app -e COPY_PGSQL_DATABASE="$REHEARSAL_DB" app php artisan migrate --database=copy_pgsql --force
  log "4/5 copy and row-by-row comparison (live MySQL, one snapshot)"
  out="$(mktemp)"
  if ! run_app -e COPY_PGSQL_DATABASE="$REHEARSAL_DB" app php artisan foodsy:db:copy --truncate-target --confirm-database="$REHEARSAL_DB" | tee "$out"; then
    rm -f "$out"; die "REHEARSAL FAILED: the copy or its verification did not pass (see above). Nothing was changed."
  fi
  rows="$(grep -oE 'Copied [0-9]+ rows' "$out" | grep -oE '[0-9]+' || echo 0)"
  rm -f "$out"
  log "5/5 the application against the copy"
  status="$(run_app -e COPY_PGSQL_DATABASE="$REHEARSAL_DB" app php artisan migrate:status --database=copy_pgsql --no-ansi)"
  if grep -qE '\bPending\b' <<< "$status"; then die "REHEARSAL FAILED: pending migrations on the copy"; fi
  state_set rehearsal_at "$(date -u +%FT%TZ)"
  state_set rehearsal_seconds "$((SECONDS - started))"
  state_set rehearsal_rows "$rows"
  log "REHEARSAL OK: $rows rows copied and verified in $((SECONDS - started)) s (the final switch needs the application stopped for about that long)"
  exit 0
fi

# ---- apply -----------------------------------------------------------------------------------------------------------
(( yes )) || die "apply needs --yes-switch (it stops the application for a few minutes)"
last="$(state_get rehearsal_at)"
[[ -n "$last" ]] || die "no successful rehearsal recorded: run '$0 rehearse' first"
age_days=$(( ( $(date +%s) - $(date -u -d "$last" +%s) ) / 86400 ))
(( age_days <= REHEARSAL_MAX_AGE_DAYS )) || die "the last rehearsal is $age_days days old (max $REHEARSAL_MAX_AGE_DAYS): run it again"

ts="$(date -u +%Y%m%dT%H%M%SZ)"
mkdir -p "$ROOT/previous"; chmod 700 "$ROOT/previous"
saved_env="$ROOT/previous/deploy.env.pre-pg-$ts"
cp -p "$ENV_FILE" "$saved_env"
mysql_pw="$(read_var "$ENV_FILE" DB_PASSWORD)"
[[ -n "$mysql_pw" ]] || die "DB_PASSWORD is empty in $ENV_FILE"
baseline_orders="$(mysql_root -D foodsy -e 'select count(*) from orders')"
baseline_users="$(mysql_root -D foodsy -e 'select count(*) from users')"
log "baseline on MySQL: $baseline_orders orders, $baseline_users users"

cron_was_active=0
if $SYSTEMCTL is-active --quiet foodsy-cron.timer 2>/dev/null; then cron_was_active=1; fi
rolled_back=0
rollback() {
  (( rolled_back )) && return
  rolled_back=1
  log "ERROR: going back to MySQL (the application has not been changed on the database side)"
  cp -p "$saved_env" "$ENV_FILE"
  compose up -d --no-deps --wait app || log "WARNING: the application did not come back healthy: check by hand (MySQL data untouched)"
  if (( cron_was_active )); then $SYSTEMCTL start foodsy-cron.timer || true; fi
  log "ROLLED BACK to MySQL. The PostgreSQL data (if any) is left for inspection."
}
armed=0     # 1 from the moment the application is stopped until the switch is complete
finished=0
# any exit (error, die, signal) between stopping the application and the end of the checks puts everything back on MySQL
on_exit() {
  local rc=$?
  if (( armed && ! finished )); then rollback; fi
  exit "$rc"
}
trap on_exit EXIT
trap 'exit 1' INT TERM

armed=1
if (( cron_was_active )); then
  $SYSTEMCTL stop foodsy-cron.timer
  for _ in $(seq 1 120); do $SYSTEMCTL is-active --quiet foodsy-cron.service 2>/dev/null || break; sleep 5; done
  ! $SYSTEMCTL is-active --quiet foodsy-cron.service 2>/dev/null || die "the demo cron is still running after 10 minutes"
fi

log "1/7 verified MySQL backup"
"$SCRIPTS/mysql_backup.sh"
log "2/7 PostgreSQL up"
start_pg
log "3/7 stopping the application (downtime starts)"
compose stop app
log "4/7 schema on PostgreSQL"
run_app app php artisan migrate --database=copy_pgsql --force
log "5/7 copy and row-by-row comparison"
run_app app php artisan foodsy:db:copy --truncate-target --confirm-database=foodsy
log "6/7 flipping the application to PostgreSQL"
set_var "$ENV_FILE" MYSQL_APP_PASSWORD "$mysql_pw"
set_var "$ENV_FILE" PG_APP_PASSWORD "$pg_app_pw"
set_var "$ENV_FILE" DB_CONNECTION pgsql
set_var "$ENV_FILE" DB_HOST pg
set_var "$ENV_FILE" DB_PORT 5432
set_var "$ENV_FILE" DB_PASSWORD "$pg_app_pw"
set_var "$ENV_FILE" COMPOSE_PROFILES pg
compose up -d --wait

log "7/7 checks on the running application"
code="$(compose exec -T app php -r 'echo @file_get_contents("http://127.0.0.1/api/types") === false ? "0" : "200";')"
[[ "$code" == "200" ]] || die "GET /api/types did not answer"
orders="$(pg_sql -d foodsy -c 'select count(*) from orders')"
users="$(pg_sql -d foodsy -c 'select count(*) from users')"
[[ "$orders" == "$baseline_orders" && "$users" == "$baseline_users" ]] || die "the counts on PostgreSQL ($orders orders, $users users) differ from MySQL ($baseline_orders, $baseline_users)"
compose exec -T app php artisan foodsy:demo:status >/dev/null || log "WARNING: foodsy:demo:status reported a problem (not a reason to go back: look at it)"

finished=1
trap - EXIT INT TERM
state_set switched_at "$(date -u +%FT%TZ)"
state_set switched_orders "$orders"
state_set database pgsql
log "the application runs on PostgreSQL: $orders orders, $users users (downtime about $((SECONDS)) s since the start)"

log "first PostgreSQL backup and restore proof"
"$SCRIPTS/pg_backup.sh"
"$SCRIPTS/pg_restore_check.sh" --compare-live || log "WARNING: the restore proof failed: run pg_restore_check.sh by hand before anything else"
if (( cron_was_active )); then $SYSTEMCTL start foodsy-cron.timer || log "WARNING: could not restart foodsy-cron.timer"; fi
for unit in foodsy-pgbackup.timer foodsy-pgmonitor.timer; do
  if [[ -f "/etc/systemd/system/$unit" ]]; then $SYSTEMCTL enable --now "$unit" || log "WARNING: could not enable $unit"; else log "NOTE: $unit is not installed (deploy/host/): install it to schedule backups and monitoring"; fi
done
log "DONE. MySQL still holds the data as of the switch: rollback_to_mysql.sh fast|full. Do not delete MySQL yet (decommission_mysql.sh)."
