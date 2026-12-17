#!/usr/bin/env bash
# Daily demo-data job on the Hetzner VM: runs `php artisan foodsy:cron` inside the running app container.
# Started by foodsy-cron.timer (deploy/host/). foodsy:cron decides by itself what is due, catches up skipped days,
# holds the shared DemoLock and exits 0 when the demo is switched off. It never installs, never migrates.
# - skipped (exit 0) while a release is in progress: the release lock is the same file pull_release.sh takes;
# - the exit code of Artisan is returned, so a failed task shows in `systemctl status foodsy-cron.service`;
# - nothing is printed except what foodsy:cron prints (counts and durations, never data).
set -euo pipefail

log() { echo "foodsy_cron: $*"; }

[[ $# -eq 0 ]] || { echo "foodsy_cron: takes no arguments" >&2; exit 1; }

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
COMPOSE_FILE="${FOODSY_COMPOSE_FILE:-$ROOT/docker-compose.prod.yml}"
ENV_FILE="${FOODSY_DEPLOY_ENV:-$ROOT/deploy.env}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"

[[ -f "$COMPOSE_FILE" ]] || { echo "foodsy_cron: $COMPOSE_FILE not found" >&2; exit 1; }

exec 9>"$LOCK_FILE"
flock -n 9 || { log "a release is in progress: nothing done, the next run catches up"; exit 0; }

exec docker compose -p foodsy -f "$COMPOSE_FILE" --env-file "$ENV_FILE" exec -T app php artisan foodsy:cron
