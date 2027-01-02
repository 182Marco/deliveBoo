#!/usr/bin/env bash
# Shared helpers of the PostgreSQL scripts (pg_backup.sh, pg_restore_check.sh, pg_monitor.sh, switch_to_postgres.sh,
# rollback_to_mysql.sh, decommission_mysql.sh). SOURCED, never run. No secret is ever printed or put on a command line:
# passwords are read as text from the 600 env files and handed to containers through the environment of `docker`.
#
#   FOODSY_ROOT          default /srv/foodsy        (.env, db.env, pg.env, deploy.env, scripts/)
#   FOODSY_DATA_DIR      default /srv/data/foodsy   (Volume: mysql/, postgres/, storage/, backups/)
#   FOODSY_PROJECT       default foodsy             (compose project)
#   FOODSY_COMPOSE_FILE / FOODSY_DEPLOY_ENV         override the paths below (tests, rehearsals)
#   FOODSY_SYSTEMCTL     default systemctl          (tests replace it)
#   FOODSY_LOCK_FILE     default /run/foodsy-release.lock (the lock pull_release.sh and foodsy_cron.sh take)

# shellcheck disable=SC2034  # the variables below are used by the scripts that source this file
ROOT="${FOODSY_ROOT:-/srv/foodsy}"
DATA="${FOODSY_DATA_DIR:-/srv/data/foodsy}"
PROJECT="${FOODSY_PROJECT:-foodsy}"
COMPOSE_FILE="${FOODSY_COMPOSE_FILE:-$ROOT/docker-compose.prod.yml}"
ENV_FILE="${FOODSY_DEPLOY_ENV:-$ROOT/deploy.env}"
PG_ENV="${FOODSY_PG_ENV:-$ROOT/pg.env}"
DB_ENV="${FOODSY_DB_ENV:-$ROOT/db.env}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"
SYSTEMCTL="${FOODSY_SYSTEMCTL:-systemctl}"
BACKUP_DIR="$DATA/backups"
STATE_FILE="${FOODSY_SWITCH_STATE:-$ROOT/switch.state}"
SCRIPT_NAME="$(basename "${0:-foodsy}")"

log() { printf '%s %s: %s\n' "$(date -u +%FT%TZ)" "$SCRIPT_NAME" "$*"; }
die() { log "ERROR: $*" >&2; exit 1; }

# value of KEY in a KEY=VALUE file, read as text (never sourced); empty if absent
read_var() {
  local file="$1" key="$2"
  [[ -f "$file" ]] || { printf ''; return 0; }
  awk -v k="$key" 'index($0, k "=") == 1 { sub("^" k "=", ""); v = $0 } END { printf "%s", v }' "$file"
}

# rewrites KEY=VALUE in an env file atomically, keeping mode 600
set_var() {
  local file="$1" key="$2" value="$3" tmp
  tmp="$(mktemp "$(dirname "$file")/.env.XXXXXX")"
  grep -v -E "^${key}=" "$file" > "$tmp" || true
  printf '%s=%s\n' "$key" "$value" >> "$tmp"
  chmod 600 "$tmp"
  mv "$tmp" "$file"
}

unset_var() {
  local file="$1" key="$2" tmp
  tmp="$(mktemp "$(dirname "$file")/.env.XXXXXX")"
  grep -v -E "^${key}=" "$file" > "$tmp" || true
  chmod 600 "$tmp"
  mv "$tmp" "$file"
}

compose() { docker compose -p "$PROJECT" -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"; }

# the same with the PostgreSQL profile on, whatever deploy.env says (does not touch deploy.env)
compose_pg() { compose --profile pg "$@"; }

# psql / pg_dump / pg_restore run INSIDE the container as the superuser over the local socket (trust): no password anywhere
pg_exec() { compose_pg exec -T pg "$@"; }
pg_sql() { pg_exec psql -U foodsy_admin -X -A -t -v ON_ERROR_STOP=1 "$@"; }

# artisan in the application container; with FOODSY_APP_STOPPED=1 (a restore) in a throwaway one, so that the site stays closed
app_artisan() {
  if [[ -n "${FOODSY_APP_STOPPED:-}" ]]; then
    compose_pg run --rm --no-deps -T app php artisan "$@" </dev/null
  else
    compose exec -T app php artisan "$@" </dev/null
  fi
}

# the views and the functions of the schema `agent` in database $1 that belong to a role row-level security does not stop (a superuser, a role
# with BYPASSRLS, the owner of the tables): what `pg_restore --no-owner` leaves behind. Every line is a hole: the agent would read every row.
agent_owner_holes() {
  pg_sql -d "$1" -c "select 'agent.' || x.name || ' is owned by ' || r.rolname from (select relname as name, relowner as owner from pg_class where relnamespace = to_regnamespace('agent') and relkind = 'v' union all select proname, proowner from pg_proc where pronamespace = to_regnamespace('agent')) x join pg_roles r on r.oid = x.owner where r.rolsuper or r.rolbypassrls or r.rolcanlogin order by 1"
}

mysql_root() {
  # root password expanded inside the container
  # shellcheck disable=SC2016  # the expansion is meant to happen inside the container
  compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot --batch --skip-column-names "$@"' sh "$@"
}

state_get() { read_var "$STATE_FILE" "$1"; }
state_set() {
  [[ -f "$STATE_FILE" ]] || { : > "$STATE_FILE"; chmod 600 "$STATE_FILE"; }
  set_var "$STATE_FILE" "$1" "$2"
}

need_private() {
  [[ -f "$1" ]] || die "$1 does not exist"
  local mode; mode="$(stat -c %a "$1" 2>/dev/null || stat -f %Lp "$1")"
  (( (8#$mode & 077) == 0 )) || die "$1 is readable by group or others (mode $mode): use 600"
}

sha256_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$@"; else shasum -a 256 "$@"; fi
}

# the lock of the release and of the demo cron (pull_release.sh, foodsy_cron.sh): taken for the whole operation
take_release_lock() {
  exec 9>"$LOCK_FILE"
  flock -n 9 || die "a release or another database operation is in progress: nothing done"
}
