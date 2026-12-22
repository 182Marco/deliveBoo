#!/usr/bin/env bash
# Pull-based deploy of Foodsy on the Hetzner VM (DEPLOYMENT_HETZNER_PLAN.md, sections 16.3 to 16.5).
# Run by the systemd timer foodsy-release.timer, or by hand. The CI never connects to the VM.
#
#   1. pulls the release image (read-only) and takes out its manifest, compose file and manifest tool
#   2. does nothing if the application digest is the one already running, or the one that failed last time
#   3. keeps the current compose file and deploy.env, starts the new digest and waits for the health check
#      (the HEALTHCHECK of the image, through `up --wait`)
#   4. if the new release is not healthy, goes back to the previous digest: CODE only, never DATA
#
# Robustness (incident of 2026-12-19: "removal of container ... is already in progress", then the rollback failed too):
#   - one operation at a time: flock on the lock file shared with foodsy_cron.sh, foodsy_agent_prune.sh and foodsy_compose.sh;
#   - before every `up` it waits for a container that Docker is still removing, and retries `up` when Docker says so;
#   - an unexpected error after the files were changed puts the previous files back (never leaves a half-installed release);
#   - with the digest already installed it still checks that the app is running and healthy, and brings it up if not
#     (same image, same data: it never recreates anything on its own judgement);
#   - /srv/foodsy/MAINTENANCE pauses every action of this script WITHOUT stopping the timer (see deploy/README.md);
#   - every result is one journal line and the file $STATE_DIR/last_release.status (no secrets).
#
# Never here: migrations, seeders, `migrate:fresh`, `down -v`, deletion of the data directories.
set -euo pipefail

STATE_DIR="${FOODSY_STATE_DIR:-/srv/foodsy}"
RELEASE_IMAGE="${FOODSY_RELEASE_IMAGE:-ghcr.io/182marco/foodsy-release:prod}"
WAIT_TIMEOUT="${FOODSY_WAIT_TIMEOUT:-180}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"
PROJECT="${FOODSY_PROJECT:-foodsy}"
REMOVAL_WAIT="${FOODSY_REMOVAL_WAIT:-90}"   # seconds to wait for a container Docker is still removing
UP_ATTEMPTS="${FOODSY_UP_ATTEMPTS:-3}"      # `up` is tried again only when Docker reports a removal in progress
RETRY_PAUSE="${FOODSY_RETRY_PAUSE:-10}"
POLL="${FOODSY_POLL:-2}"

ENV_FILE="$STATE_DIR/deploy.env"
COMPOSE_FILE="$STATE_DIR/docker-compose.prod.yml"
PREVIOUS_DIR="$STATE_DIR/previous"
# the validator is installed BY HAND on the VM and never replaced by a release: a release cannot approve itself
VALIDATOR="$STATE_DIR/release_manifest.py"
MAINTENANCE_FILE="${FOODSY_MAINTENANCE_FILE:-$STATE_DIR/MAINTENANCE}"
STATUS_FILE="$STATE_DIR/last_release.status"

log() { printf '%s %s\n' "$(date -u +%FT%TZ)" "$*"; }
die() { log "ERROR: $*" >&2; exit 1; }

read_var() {
  # value of KEY in deploy.env, empty if absent
  grep -E "^$1=" "$ENV_FILE" 2>/dev/null | tail -n 1 | cut -d= -f2- || true
}

set_var() {
  # rewrites KEY=VALUE in deploy.env (the other lines stay as they are)
  local key="$1" value="$2" tmp
  tmp="$(mktemp "$STATE_DIR/.deploy.env.XXXXXX")"
  grep -v -E "^$key=" "$ENV_FILE" > "$tmp" || true
  printf '%s=%s\n' "$key" "$value" >> "$tmp"
  chmod 600 "$tmp"
  mv "$tmp" "$ENV_FILE"
}

compose() {
  docker compose -p foodsy -f "$COMPOSE_FILE" --env-file "$ENV_FILE" "$@"
}

status() {
  # one line of state for whoever looks at the VM; never a secret
  if printf 'time=%s\nresult=%s\ncommit=%s\ndetail=%s\n' "$(date -u +%FT%TZ)" "$1" "${2:-}" "${3:-}" > "$STATUS_FILE.tmp" 2>/dev/null; then
    mv "$STATUS_FILE.tmp" "$STATUS_FILE" 2>/dev/null || true
  fi
  return 0
}

project_containers() {
  docker ps -a -q --filter "label=com.docker.compose.project=$PROJECT" 2>/dev/null || true
}

container_state() { docker inspect -f '{{.State.Status}}' "$1" 2>/dev/null || echo gone; }
container_health() { docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$1" 2>/dev/null || echo none; }
container_image() { docker inspect -f '{{.Config.Image}}' "$1" 2>/dev/null || true; }
container_service() { docker inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "$1" 2>/dev/null || true; }

wait_for_removal() {
  # Docker answers "removal of container ... is already in progress" / "marked for removal and cannot be started" when a
  # container is still being removed (or is `dead`). Wait for it to disappear; a `dead` APPLICATION container (code only,
  # data are bind mounts) is removed without force. Never touches the database container.
  local deadline=$(( SECONDS + REMOVAL_WAIT )) id state busy
  while :; do
    busy=0
    for id in $(project_containers); do
      state="$(container_state "$id")"
      case "$state" in
        removing) busy=1 ;;
        dead)
          if [ "$(container_service "$id")" = app ]; then
            log "app container $id is dead: removing it (no force; data are on bind mounts)"
            docker rm "$id" >/dev/null 2>&1 || busy=1
          else
            busy=1
          fi
          ;;
      esac
    done
    [ "$busy" = 0 ] && return 0
    if [ "$SECONDS" -ge "$deadline" ]; then
      log "WARNING: a container is still being removed after ${REMOVAL_WAIT}s"
      return 1
    fi
    log "a container is being removed: waiting"
    sleep "$POLL"
  done
}

diagnostics() {
  # what the journal needs to understand a failure: states only (never environment, never data, never application logs)
  log "diagnostics: containers of project $PROJECT"
  local id
  for id in $(project_containers); do
    log "  $(container_service "$id") $id state=$(container_state "$id") health=$(container_health "$id")"
  done
  log "  APP_IMAGE=$(read_var APP_IMAGE) COMMIT=$(read_var COMMIT) FAILED_APP=$(read_var FAILED_APP)"
}

up_and_wait() {
  # `--wait` returns only when every service with a healthcheck is healthy. Only a removal race is retried: a real
  # health failure goes straight to the caller (rollback), it is not repeated.
  local attempt=1 out="$work/up.out"
  while :; do
    wait_for_removal || true
    if compose up -d --wait --wait-timeout "$WAIT_TIMEOUT" >"$out" 2>&1; then
      cat "$out"
      return 0
    fi
    cat "$out" >&2
    if [ "$attempt" -lt "$UP_ATTEMPTS" ] \
      && grep -qiE 'removal of container|marked for removal|already in progress|is dead|No such container' "$out"; then
      log "docker was still removing a container (attempt $attempt of $UP_ATTEMPTS): trying again"
      attempt=$(( attempt + 1 ))
      sleep "$RETRY_PAUSE"
      continue
    fi
    diagnostics
    return 1
  done
}

app_ok() {
  # running, not reported unhealthy ("starting" is left alone), and created from the image deploy.env declares
  # (a deploy killed half-way can leave a container of the other image running: `up` makes it match again)
  local id found=0 want
  want="$(read_var APP_IMAGE)"
  for id in $(project_containers); do
    [ "$(container_service "$id")" = app ] || continue
    found=1
    [ "$(container_state "$id")" = running ] || return 1
    [ "$(container_health "$id")" = unhealthy ] && return 1
    if [ -n "$want" ] && [ "$(container_image "$id")" != "$want" ]; then return 1; fi
  done
  [ "$found" = 1 ]
}

heal() {
  # the installed digest is the right one but the container is not running or not healthy: bring it up, same image
  app_ok && return 0
  log "WARNING: the application container is not running, not healthy or not on the declared image although $1 is installed: bringing it up (declared image, data untouched)"
  if up_and_wait; then
    link_storage
    log "the application is healthy again"
    status healed "$(read_var COMMIT)" "app was not healthy"
    return 0
  fi
  status heal-failed "$(read_var COMMIT)" "app is not healthy and could not be brought up"
  return 1
}

restore_previous() {
  # puts the files of the previous release back; containers are left to the next `up`
  cp -p "$PREVIOUS_DIR/deploy.env" "$ENV_FILE"
  [ -f "$PREVIOUS_DIR/docker-compose.prod.yml" ] && cp -p "$PREVIOUS_DIR/docker-compose.prod.yml" "$COMPOSE_FILE"
  return 0
}

link_storage() {
  # public/storage must point at storage/app/public (uploads). Idempotent; a failure is a warning, not a rollback.
  compose exec -T app sh -c 'test -L public/storage || ln -s ../storage/app/public public/storage' \
    || log "WARNING: could not create public/storage; uploaded images will not be served until it exists"
}

command -v docker >/dev/null || die "docker is not installed"
# deploy.env may be empty on the very first deploy: APP_IMAGE is written by this script, never by hand
[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing: create it empty, mode 600 (deploy/README.md)"

exec 9>"$LOCK_FILE"
flock -n 9 || { log "another release or another operation on Foodsy is in progress: nothing to do"; exit 0; }

if [ -e "$MAINTENANCE_FILE" ]; then
  log "paused: $MAINTENANCE_FILE exists (remove it to resume; the timer keeps running)"
  exit 0
fi

work="$(mktemp -d)"
changed=0   # 1 while deploy.env / the compose file are the new ones and nothing has confirmed or rolled back yet
# shellcheck disable=SC2317,SC2329  # called by the EXIT trap below, which shellcheck does not follow
on_exit() {
  local rc=$?
  rm -rf "$work"
  if [ "$changed" = 1 ] && [ "$rc" != 0 ]; then
    log "unexpected error (exit $rc) after the release files were changed: putting the previous files back"
    restore_previous || true
    status error "" "unexpected error; previous files restored"
  fi
}
trap on_exit EXIT
# bash does not run the EXIT trap when systemd stops the unit (SIGTERM, TimeoutStartSec): turn the signals into a normal exit
trap 'exit 143' TERM INT HUP

fetch_release() {
  log "pulling $RELEASE_IMAGE"
  docker pull -q "$RELEASE_IMAGE" >/dev/null || return 1
  # the image is FROM scratch and has no command: docker create needs one, it is never run
  local container
  container="$(docker create "$RELEASE_IMAGE" /release)" || return 1
  docker cp "$container:/release/." "$work" >/dev/null || { docker rm "$container" >/dev/null 2>&1 || true; return 1; }
  docker rm "$container" >/dev/null
}
if ! fetch_release; then
  status fetch-failed "" "could not pull the release image"
  die "could not pull or read $RELEASE_IMAGE (network, registry or GHCR login): nothing changed, the next run tries again"
fi

[ -f "$VALIDATOR" ] || die "$VALIDATOR is missing: install the validator from the repository by hand first"
for file in release.json docker-compose.prod.yml; do
  [ -f "$work/$file" ] || die "the release image has no $file"
done
python3 "$VALIDATOR" validate "$work/release.json" >/dev/null 2>&1 \
  || die "the release manifest is not valid: nothing deployed"

new_app="$(python3 "$VALIDATOR" field "$work/release.json" app)"
new_commit="$(python3 "$VALIDATOR" field "$work/release.json" commit)"
current_app="$(read_var APP_IMAGE)"
failed_app="$(read_var FAILED_APP)"

if [ "$new_app" = "$current_app" ]; then
  log "already running $new_app: nothing to do"
  heal "$new_app" || exit 1
  exit 0
fi
if [ "$new_app" = "$failed_app" ]; then
  log "$new_app already failed its health check: not retried until a new release"
  heal "$current_app" || exit 1
  exit 0
fi

# the previous state is kept for the rollback; on the very first deploy there is none
# the previous state holds deploy.env (secrets): the directory is 700
mkdir -p "$PREVIOUS_DIR"
chmod 700 "$PREVIOUS_DIR"
cp -p "$ENV_FILE" "$PREVIOUS_DIR/deploy.env"
had_previous=0
if [ -f "$COMPOSE_FILE" ]; then
  cp -p "$COMPOSE_FILE" "$PREVIOUS_DIR/docker-compose.prod.yml"
  had_previous=1
else
  rm -f "$PREVIOUS_DIR/docker-compose.prod.yml"
fi

changed=1
install -m 0644 "$work/docker-compose.prod.yml" "$COMPOSE_FILE.new"
mv "$COMPOSE_FILE.new" "$COMPOSE_FILE"
set_var APP_IMAGE "$new_app"
set_var COMMIT "$new_commit"

log "deploying $new_app (commit $new_commit)"
if up_and_wait; then
  changed=0
  link_storage
  log "release $new_commit is healthy"
  status deployed "$new_commit" "healthy"
  exit 0
fi

log "health check failed for $new_commit"
if [ "$had_previous" != 1 ]; then
  set_var FAILED_APP "$new_app"
  changed=0
  status failed "$new_commit" "first release, nothing to go back to"
  die "this was the first release: nothing to go back to. The container is left as it is; fix it by hand (deploy/README.md)"
fi

log "going back to the previous release"
restore_previous
set_var FAILED_APP "$new_app"
changed=0
if up_and_wait; then
  log "back on $(read_var APP_IMAGE); $new_app is recorded as failed and will not be retried"
  status rolled-back "$new_commit" "back on the previous release"
  exit 1
fi
status rollback-failed "$new_commit" "the previous release is not healthy either"
die "the previous release is not healthy either: intervene by hand (data untouched); the next run will try to bring the app up again"
