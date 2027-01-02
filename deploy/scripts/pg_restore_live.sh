#!/usr/bin/env bash
# Emergency restore: puts a PostgreSQL backup in the place of the live database `foodsy`. Run ON THE VM as the operator.
#   pg_restore_live.sh FILE            dry run: checks the dump and prints the steps, changes nothing
#   pg_restore_live.sh FILE --apply    does it; the site is closed from the first step to the last
# The site is opened again ONLY after `foodsy:agent:check` has passed on the restored database. At any error it stays closed, with
# /srv/foodsy/MAINTENANCE in place (so that pull_release.sh does not bring it up), and the message says where it stopped.
# - the dump is restored into a NEW database, with the owners it was saved with: with `pg_restore --no-owner` the views of the AI agent would
#   belong to the superuser, who is not subject to row-level security, and a guest would read every order and account;
# - the live database is never dropped: it is renamed foodsy_before_<UTC> and stays until the operator removes it;
# - then: roles, settings and revoked functions (pg_agent_roles.sh), migrations newer than the dump, schema `agent` rebuilt, check.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"

usage="usage: $0 FILE [--apply]"
file="${1:-}"
[[ -n "$file" && "$file" != -* ]] || die "$usage"
case "${2:-}" in
  "") apply=0 ;;
  --apply) apply=1 ;;
  *) die "$usage" ;;
esac
pause="${FOODSY_MAINTENANCE_FILE:-$ROOT/MAINTENANCE}"
fresh="foodsy_restoring"
before="foodsy_before_$(date -u +%Y%m%dt%H%M%Sz)"

[[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE not found"
[[ -f "$file" ]] || die "$file not found"
[[ -f "$file.sha256" ]] || die "$file.sha256 is missing"
( cd "$(dirname "$file")" && sha256_of -c "$(basename "$file").sha256" >/dev/null ) || die "the checksum of $(basename "$file") does not match"

if (( ! apply )); then
  log "dry run: the checksum of $(basename "$file") is right. With --apply: close the site, restore into $fresh, rename foodsy to $before and $fresh to foodsy, protect, migrate, check, open the site"
  exit 0
fi

take_release_lock
paused_before=0
[[ ! -e "$pause" ]] || paused_before=1
step="closing the site"
trap 'code=$?; if (( code )); then log "ERROR: stopped while $step. THE SITE STAYS CLOSED and $pause stays in place. Do not open it before foodsy:agent:check passes (deploy/README.md, Ripristino)" >&2; fi' EXIT
touch "$pause"
compose stop app

export FOODSY_APP_STOPPED=1
step="preparing the roles of the AI agent"     # the dump gives the views to them: on a new cluster they do not exist yet
"$HERE/pg_agent_roles.sh" --apply

step="restoring $(basename "$file")"
pg_sql -d postgres -c "DROP DATABASE IF EXISTS $fresh" >/dev/null
pg_sql -d postgres -c "CREATE DATABASE $fresh OWNER foodsy TEMPLATE template0 ENCODING 'UTF8' LC_COLLATE 'en_US.utf8' LC_CTYPE 'en_US.utf8'" >/dev/null
pg_sql -d postgres -c "REVOKE ALL ON DATABASE $fresh FROM PUBLIC" >/dev/null
pg_exec pg_restore -U foodsy_admin -d "$fresh" --exit-on-error < "$file"

step="putting the restored database in place"
pg_sql -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = 'foodsy'" >/dev/null
# one transaction: there is never a moment without a database called foodsy. The old one is closed to everybody but its owner and the superuser
pg_sql -d postgres -c "BEGIN; REVOKE ALL ON DATABASE foodsy FROM PUBLIC, foodsy_agent; ALTER DATABASE foodsy RENAME TO $before; ALTER DATABASE $fresh RENAME TO foodsy; COMMIT" >/dev/null
log "the previous database is kept as $before"

step="protecting the restored database"        # settings and revoked functions belong to one database: the new one has none
"$HERE/pg_agent_roles.sh" --apply
step="running the migrations newer than the dump"
app_artisan migrate --force
step="rebuilding the schema of the AI agent"
app_artisan foodsy:agent:install --skip-roles
step="checking the perimeter of the AI agent"
holes="$(agent_owner_holes foodsy)"
[[ -z "$holes" ]] || die "$holes"
app_artisan foodsy:agent:check

step="opening the site"
unset FOODSY_APP_STOPPED
# the same container, never recreated here (only a release does that); what it cached about the previous database goes
compose start app
app_artisan cache:clear || log "cache not cleared: figures of the previous database may show for 10 minutes"
if (( ! paused_before )); then rm -f "$pause"; fi
log "ok: restored from $(basename "$file") and verified. When you are sure: DROP DATABASE $before"
