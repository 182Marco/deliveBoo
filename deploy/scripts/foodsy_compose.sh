#!/usr/bin/env bash
# The way to run a state-changing `docker compose` command on the Foodsy VM by hand.
#   foodsy_compose.sh up -d --wait         (any compose subcommand and its arguments)
# It takes the same lock as pull_release.sh, foodsy_cron.sh and foodsy_agent_prune.sh (/run/foodsy-release.lock), so a manual
# `up`/`restart`/`rm` can never overlap the timer's deploy (the incident of 2026-12-19 was a Docker removal in progress meeting
# another compose command), and holds it until the command ends.
# - waits up to FOODSY_LOCK_WAIT seconds (default 600) for a running release, then gives up without doing anything;
# - runs WITHOUT the lock, because they cannot recreate or remove anything: ps logs config images top port ls version events
#   and `exec` (migrate:status, tinker, psql, php -v ... also while a release or the daily cron is running);
# - refuses `down`, `rm -v`, `rm -f`, `--remove-orphans`: nothing here deletes data or foreign containers;
# - refuses `stop`, `kill`, `pause` unless /srv/foodsy/MAINTENANCE exists: pull_release.sh would bring a stopped app up again
#   at its next run (that is its job: self-repair), so a deliberate stop starts with `touch /srv/foodsy/MAINTENANCE`;
# - the compose project, files and env are the ones of pull_release.sh (FOODSY_ROOT, default /srv/foodsy).
set -euo pipefail

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
COMPOSE_FILE="${FOODSY_COMPOSE_FILE:-$ROOT/docker-compose.prod.yml}"
ENV_FILE="${FOODSY_DEPLOY_ENV:-$ROOT/deploy.env}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"
LOCK_WAIT="${FOODSY_LOCK_WAIT:-600}"
PROJECT="${FOODSY_PROJECT:-foodsy}"
MAINTENANCE_FILE="${FOODSY_MAINTENANCE_FILE:-$ROOT/MAINTENANCE}"

die() { echo "foodsy_compose: $*" >&2; exit 1; }

[[ $# -ge 1 ]] || die "usage: $0 <compose subcommand> [arguments]  (see deploy/README.md)"
[[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE not found"

# the subcommand is the first word that is not an option or the value of a global option (--profile pg ps)
sub=""
idx=0
args=("$@")
while (( idx < ${#args[@]} )); do
  arg="${args[idx]}"
  case "$arg" in
    --profile|-p|--project-name|-f|--file|--env-file|--project-directory|--ansi|--parallel|--progress) idx=$(( idx + 2 )); continue ;;
    -*) idx=$(( idx + 1 )); continue ;;
    *) sub="$arg"; break ;;
  esac
done
[[ -n "$sub" ]] || die "no compose subcommand in: $*"
rest=("${args[@]:idx+1}")

# options of the subcommand itself only: what follows `exec SERVICE` belongs to the command run inside the container
if [[ "$sub" != exec && "$sub" != run ]]; then
  for arg in "${rest[@]+"${rest[@]}"}"; do
    case "$arg" in --remove-orphans) die "refused: --remove-orphans removes containers that are not Foodsy's" ;; esac
  done
fi
case "$sub" in
  down) die "refused: \`down\` removes the containers; use \`stop\`/\`up -d\` (never \`down -v\`)" ;;
  rm) for arg in "${rest[@]+"${rest[@]}"}"; do
        case "$arg" in -f|--force|-v|--volumes) die "refused: rm $arg" ;; esac
      done ;;
  stop|kill|pause)
    [[ -e "$MAINTENANCE_FILE" ]] || die "refused: pull_release.sh would bring the app up again within 5 minutes. Pause it first: touch $MAINTENANCE_FILE (and rm it afterwards)" ;;
esac

run() { docker compose -p "$PROJECT" -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"; }

case "$sub" in
  ps|logs|config|images|top|port|ls|version|events|exec) exec docker compose -p "$PROJECT" -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@" ;;
esac

exec 9>"$LOCK_FILE"
flock -w "$LOCK_WAIT" 9 || die "a release or another operation is still running after ${LOCK_WAIT}s: nothing done"
run "$@"
