#!/usr/bin/env bash
# Preflight of Foodsy on the VM, before any `docker compose up`. Read-only: starts nothing, changes nothing.
# It NEVER prints a value of a secret: keys are read as text (never sourced), passwords are compared by their SHA-256.
# Exit 0 = everything is in place; exit 1 at the first failed check (the message names the check, not the value).
#
#   FOODSY_ROOT       default /srv/foodsy      (.env, db.env, deploy.env: system disk, 600)
#   FOODSY_DATA_DIR   default /srv/data/foodsy (Volume: mysql/, postgres/, storage/, backups/)
set -euo pipefail

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
DATA="${FOODSY_DATA_DIR:-/srv/data/foodsy}"
MIN_PASSWORD=16

fail() { echo "preflight FAIL: $*" >&2; exit 1; }

# value of KEY in a KEY=VALUE file, read as text, never executed; empty if absent
read_var() {
  local file="$1" key="$2"
  awk -v k="$key" 'index($0, k "=") == 1 { sub("^" k "=", ""); v = $0 } END { printf "%s", v }' "$file"
}

has_var() { grep -q "^$2=." "$1"; }

mode_of() { stat -c %a "$1" 2>/dev/null || stat -f %Lp "$1"; }

sha() { printf '%s' "$1" | openssl dgst -sha256 | awk '{print $NF}'; }

need_private() {
  [[ -f "$1" ]] || fail "$1 does not exist"
  local mode; mode="$(mode_of "$1")"
  (( (8#$mode & 077) == 0 )) || fail "$1 is readable by group or others (mode $mode): use 600"
}

# 1) .env of the application: present, private, with an application key
need_private "$ROOT/.env"
has_var "$ROOT/.env" APP_KEY || fail "APP_KEY is empty in $ROOT/.env"
[[ "$(read_var "$ROOT/.env" APP_DEBUG)" != "true" ]] || fail "APP_DEBUG is true in $ROOT/.env"

# 2) database credentials: present, long enough, root and application passwords differ
need_private "$ROOT/db.env"
root_pw="$(read_var "$ROOT/db.env" MYSQL_ROOT_PASSWORD)"
app_pw="$(read_var "$ROOT/db.env" MYSQL_PASSWORD)"
[[ -n "$root_pw" ]] || fail "MYSQL_ROOT_PASSWORD is empty in $ROOT/db.env"
[[ -n "$app_pw" ]] || fail "MYSQL_PASSWORD is empty in $ROOT/db.env"
(( ${#root_pw} >= MIN_PASSWORD )) || fail "MYSQL_ROOT_PASSWORD is shorter than $MIN_PASSWORD characters"
(( ${#app_pw} >= MIN_PASSWORD )) || fail "MYSQL_PASSWORD is shorter than $MIN_PASSWORD characters"
[[ "$(sha "$root_pw")" != "$(sha "$app_pw")" ]] || fail "root and application passwords must differ"

# 3) deploy.env: a digest for the application, and the application password equal to MYSQL_PASSWORD
need_private "$ROOT/deploy.env"
# APP_IMAGE is written by pull_release.sh with the first release: absent before that is normal; present it must be a digest
app_image="$(read_var "$ROOT/deploy.env" APP_IMAGE)"
if [[ -n "$app_image" ]]; then
  [[ "$app_image" =~ ^ghcr\.io/[a-z0-9._/-]+@sha256:[0-9a-f]{64}$ ]] \
    || fail "APP_IMAGE in $ROOT/deploy.env is not a GHCR digest (a tag is refused); the script writes it, do not set it by hand"
fi
db_user_pw="$(read_var "$ROOT/deploy.env" DB_PASSWORD)"
[[ -n "$db_user_pw" ]] || fail "DB_PASSWORD is empty in $ROOT/deploy.env"
db_connection="$(read_var "$ROOT/deploy.env" DB_CONNECTION)"
case "${db_connection:-mysql}" in
  mysql)
    [[ "$(sha "$db_user_pw")" == "$(sha "$app_pw")" ]] \
      || fail "DB_PASSWORD in $ROOT/deploy.env differs from MYSQL_PASSWORD in $ROOT/db.env"
    ;;
  pgsql)
    # after the switch (switch_to_postgres.sh): DB_PASSWORD is the PostgreSQL application password, and the MySQL one is
    # kept as MYSQL_APP_PASSWORD for the rollback
    need_private "$ROOT/pg.env"
    pg_app_pw="$(read_var "$ROOT/pg.env" FOODSY_APP_PASSWORD)"
    [[ "$(sha "$db_user_pw")" == "$(sha "$pg_app_pw")" ]] \
      || fail "DB_PASSWORD in $ROOT/deploy.env differs from FOODSY_APP_PASSWORD in $ROOT/pg.env"
    [[ "$(read_var "$ROOT/deploy.env" DB_HOST)" == "pg" ]] || fail "DB_CONNECTION is pgsql but DB_HOST is not pg in $ROOT/deploy.env"
    [[ "$(read_var "$ROOT/deploy.env" COMPOSE_PROFILES)" == *pg* ]] || fail "DB_CONNECTION is pgsql but COMPOSE_PROFILES does not include pg"
    [[ "$(sha "$(read_var "$ROOT/deploy.env" MYSQL_APP_PASSWORD)")" == "$(sha "$app_pw")" ]] \
      || fail "MYSQL_APP_PASSWORD in $ROOT/deploy.env differs from MYSQL_PASSWORD in $ROOT/db.env (the rollback needs it)"
    ;;
  *) fail "DB_CONNECTION in $ROOT/deploy.env is neither mysql nor pgsql" ;;
esac

# 3b) PostgreSQL credentials, when the migration has started (pg.env exists): private, long, distinct
if [[ -f "$ROOT/pg.env" ]]; then
  need_private "$ROOT/pg.env"
  [[ "$(read_var "$ROOT/pg.env" POSTGRES_USER)" == "foodsy_admin" ]] || fail "POSTGRES_USER is not foodsy_admin in $ROOT/pg.env"
  pg_admin_pw="$(read_var "$ROOT/pg.env" POSTGRES_PASSWORD)"
  pg_app_pw="$(read_var "$ROOT/pg.env" FOODSY_APP_PASSWORD)"
  (( ${#pg_admin_pw} >= 24 )) || fail "POSTGRES_PASSWORD is shorter than 24 characters in $ROOT/pg.env"
  (( ${#pg_app_pw} >= 24 )) || fail "FOODSY_APP_PASSWORD is shorter than 24 characters in $ROOT/pg.env"
  [[ "$(sha "$pg_admin_pw")" != "$(sha "$pg_app_pw")" ]] || fail "the PostgreSQL admin and application passwords must differ"
  [[ -d "$DATA/postgres" ]] || fail "$DATA/postgres does not exist (run deploy/scripts/prepare_dirs.sh)"
fi

# 4) the data Volume: present, with its directories; nothing is created here
[[ -d "$DATA" ]] || fail "data directory $DATA does not exist: mount the Volume first, never let compose create it"
for dir in mysql storage backups; do
  [[ -d "$DATA/$dir" ]] || fail "$DATA/$dir does not exist (run deploy/scripts/prepare_dirs.sh, dry run first)"
done

# 5) uploads belong to www-data (uid 33), and only that directory (FOODSY_STORAGE_UID exists for the tests only)
expected_uid="${FOODSY_STORAGE_UID:-33}"
owner="$(stat -c %u "$DATA/storage" 2>/dev/null || stat -f %u "$DATA/storage")"
[[ "$owner" == "$expected_uid" ]] || fail "$DATA/storage is owned by uid $owner, expected $expected_uid (www-data): run prepare_dirs.sh --apply"

echo "preflight ok"
