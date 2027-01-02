#!/usr/bin/env bash
# Creates (or repairs) the PostgreSQL roles of the AI assistant (.claude/plans/PIANO_ASSISTENTE_AI.md, D.1). Run ON THE VM as the operator,
# AFTER the release that contains the code is running and BEFORE `php artisan migrate` creates the schema `agent`.
#   pg_agent_roles.sh              dry run: prints what would be run, never a password
#   pg_agent_roles.sh --apply      runs it as foodsy_admin (superuser) on the database `foodsy`
# - the statements come from the application itself (`foodsy:agent:roles --sql`, single source also used by development and CI), so the
#   password is DB_AGENT_PASSWORD of the application environment and never appears on a command line or in this script's output;
# - idempotent: running it again changes nothing that is already right (roles, memberships, default settings, revoked functions);
# - it touches no table and no data; the schema `agent` and the row-level security come from the migration.
# - what it protects belongs to ONE database (settings, functions revoked from PUBLIC): run it again for a new or restored database; the last
#   statement verifies the result, so an incomplete run fails instead of passing for done.
# A restore from a dump goes through pg_restore_live.sh, which runs this on its own (with FOODSY_APP_STOPPED=1: the site stays closed).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"

MODE="dry"
case "${1:-}" in
  "") ;;
  --apply) MODE="apply" ;;
  *) die "usage: $0 [--apply]" ;;
esac

[[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE not found"

# the statements, generated inside the application container (it knows DB_AGENT_PASSWORD)
sql="$(app_artisan foodsy:agent:roles --sql)" || die "foodsy:agent:roles failed (is DB_AGENT_PASSWORD set in the application environment?)"
count="$(printf '%s\n' "$sql" | grep -c ';$' || true)"
(( count >= 10 )) || die "only $count statements were generated: refusing to continue"

if [[ "$MODE" == "dry" ]]; then
  log "dry run: $count statements would be run as foodsy_admin on database foodsy (use --apply)"
  printf '%s\n' "$sql" | sed -E "s/(PASSWORD )'[^']*'/\1'***'/" | cut -c1-160
  exit 0
fi

# psql reads the statements from stdin: nothing secret on a command line
printf '%s\n' "$sql" | pg_exec psql -U foodsy_admin -d foodsy -X -q -v ON_ERROR_STOP=1 >/dev/null
log "ok: $count statements applied; now run: docker compose exec app php artisan migrate --force && docker compose exec app php artisan foodsy:agent:check (exit 0 = the assistant may answer)"
