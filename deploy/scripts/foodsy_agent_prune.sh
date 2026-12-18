#!/usr/bin/env bash
# Daily retention of the AI assistant on the Hetzner VM: runs `php artisan foodsy:agent:prune` inside the running app container
# (old conversations, audit rows and usage counters; retention in config/agent.php). Started by foodsy-agent-prune.timer (deploy/host/).
# It is NOT part of foodsy:cron (the demo job is untouched), never installs, never migrates, prints only counts.
# - skipped (exit 0) while a release is in progress: same release lock as foodsy_cron.sh;
# - the exit code of Artisan is returned, so a failed run shows in `systemctl status foodsy-agent-prune.service`.
set -euo pipefail

log() { echo "foodsy_agent_prune: $*"; }

[[ $# -eq 0 ]] || { echo "foodsy_agent_prune: takes no arguments" >&2; exit 1; }

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
COMPOSE_FILE="${FOODSY_COMPOSE_FILE:-$ROOT/docker-compose.prod.yml}"
ENV_FILE="${FOODSY_DEPLOY_ENV:-$ROOT/deploy.env}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"

[[ -f "$COMPOSE_FILE" ]] || { echo "foodsy_agent_prune: $COMPOSE_FILE not found" >&2; exit 1; }

exec 9>"$LOCK_FILE"
flock -n 9 || { log "a release is in progress: nothing done, the next run catches up"; exit 0; }

exec docker compose -p foodsy -f "$COMPOSE_FILE" --env-file "$ENV_FILE" exec -T app php artisan foodsy:agent:prune
