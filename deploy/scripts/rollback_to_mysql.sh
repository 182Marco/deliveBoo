#!/usr/bin/env bash
# Puts Foodsy back on MySQL after switch_to_postgres.sh apply (.claude/plans/PIANO_POSTGRES.md).
#   rollback_to_mysql.sh fast --yes-rollback   flips the application back to the MySQL that is still there. MySQL holds the
#                                              data as of the switch: orders and accounts created on PostgreSQL since then are
#                                              NOT in it (the script prints how many; they stay in PostgreSQL and in its backup).
#   rollback_to_mysql.sh full --yes-rollback   first replaces the MySQL data with the PostgreSQL data (foodsy:db:copy in
#                                              reverse, verified row by row, after a new MySQL backup), then flips. No data loss.
# PostgreSQL is only read; after the rollback its container keeps running, untouched, for inspection.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"
SCRIPTS="${FOODSY_SCRIPTS_DIR:-$HERE}"

kind="${1:-}"
if [[ "$kind" != fast && "$kind" != full ]] || [[ "${2:-}" != "--yes-rollback" || $# -ne 2 ]]; then die "usage: $0 fast|full --yes-rollback"; fi
need_private "$ENV_FILE"
[[ "$(read_var "$ENV_FILE" DB_CONNECTION)" == "pgsql" ]] || die "the application is not on PostgreSQL: nothing to roll back"
mysql_pw="$(read_var "$ENV_FILE" MYSQL_APP_PASSWORD)"
[[ -n "$mysql_pw" ]] || die "MYSQL_APP_PASSWORD is missing in $ENV_FILE: the switch did not record the MySQL password"
take_release_lock

switched_at="$(state_get switched_at)"
since="$(pg_sql -d foodsy -c "select count(*) from orders where created_at > '${switched_at%Z}'::timestamp" 2>/dev/null || echo '?')"
log "orders created on PostgreSQL since the switch ($switched_at): $since"

cron_was_active=0
if $SYSTEMCTL is-active --quiet foodsy-cron.timer 2>/dev/null; then cron_was_active=1; $SYSTEMCTL stop foodsy-cron.timer; fi

log "PostgreSQL backup first (what is on PostgreSQL stays recoverable)"
"$SCRIPTS/pg_backup.sh"
compose stop app

if [[ "$kind" == full ]]; then
  log "MySQL backup, schema check, reverse copy"
  "$SCRIPTS/mysql_backup.sh"
  export COPY_PGSQL_PASSWORD
  COPY_PGSQL_PASSWORD="$(read_var "$ENV_FILE" PG_APP_PASSWORD)"
  compose_pg run --rm --no-deps -T -e COPY_PGSQL_PASSWORD app php artisan migrate --database=copy_mysql --force
  compose_pg run --rm --no-deps -T -e COPY_PGSQL_PASSWORD app php artisan foodsy:db:copy --from=copy_pgsql --to=copy_mysql --truncate-target --confirm-database=foodsy
fi

log "flipping the application back to MySQL"
cp -p "$ENV_FILE" "$ROOT/previous/deploy.env.pre-rollback-$(date -u +%Y%m%dT%H%M%SZ)"
set_var "$ENV_FILE" DB_PASSWORD "$mysql_pw"
unset_var "$ENV_FILE" DB_CONNECTION
unset_var "$ENV_FILE" DB_HOST
unset_var "$ENV_FILE" DB_PORT
unset_var "$ENV_FILE" PG_APP_PASSWORD
unset_var "$ENV_FILE" MYSQL_APP_PASSWORD
unset_var "$ENV_FILE" COMPOSE_PROFILES
compose up -d --no-deps --wait app
code="$(compose exec -T app php -r 'echo @file_get_contents("http://127.0.0.1/api/types") === false ? "0" : "200";')"
[[ "$code" == "200" ]] || die "GET /api/types did not answer on MySQL: look at it by hand (data untouched)"
state_set database mysql
state_set rolled_back_at "$(date -u +%FT%TZ)"
if (( cron_was_active )); then $SYSTEMCTL start foodsy-cron.timer || true; fi
log "the application runs on MySQL again ($kind rollback). PostgreSQL is still running and untouched."
