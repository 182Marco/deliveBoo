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
# Never here: migrations, seeders, `migrate:fresh`, `down -v`, deletion of the data directories.
set -euo pipefail

STATE_DIR="${FOODSY_STATE_DIR:-/srv/foodsy}"
RELEASE_IMAGE="${FOODSY_RELEASE_IMAGE:-ghcr.io/182marco/foodsy-release:prod}"
WAIT_TIMEOUT="${FOODSY_WAIT_TIMEOUT:-180}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"

ENV_FILE="$STATE_DIR/deploy.env"
COMPOSE_FILE="$STATE_DIR/docker-compose.prod.yml"
PREVIOUS_DIR="$STATE_DIR/previous"
# the validator is installed BY HAND on the VM and never replaced by a release: a release cannot approve itself
VALIDATOR="$STATE_DIR/release_manifest.py"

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

up_and_wait() {
  # `--wait` returns only when every service with a healthcheck is healthy
  compose up -d --wait --wait-timeout "$WAIT_TIMEOUT"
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
flock -n 9 || { log "another release is in progress: nothing to do"; exit 0; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

log "pulling $RELEASE_IMAGE"
docker pull -q "$RELEASE_IMAGE" >/dev/null
# the image is FROM scratch and has no command: docker create needs one, it is never run
container="$(docker create "$RELEASE_IMAGE" /release)"
docker cp "$container:/release/." "$work" >/dev/null
docker rm "$container" >/dev/null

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
  exit 0
fi
if [ "$new_app" = "$failed_app" ]; then
  log "$new_app already failed its health check: not retried until a new release"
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

install -m 0644 "$work/docker-compose.prod.yml" "$COMPOSE_FILE.new"
mv "$COMPOSE_FILE.new" "$COMPOSE_FILE"
set_var APP_IMAGE "$new_app"
set_var COMMIT "$new_commit"

log "deploying $new_app (commit $new_commit)"
if up_and_wait; then
  link_storage
  log "release $new_commit is healthy"
  exit 0
fi

log "health check failed for $new_commit"
if [ "$had_previous" != 1 ]; then
  set_var FAILED_APP "$new_app"
  die "this was the first release: nothing to go back to. The container is left as it is; fix it by hand (deploy/README.md)"
fi

log "going back to the previous release"
cp -p "$PREVIOUS_DIR/deploy.env" "$ENV_FILE"
cp -p "$PREVIOUS_DIR/docker-compose.prod.yml" "$COMPOSE_FILE"
set_var FAILED_APP "$new_app"
if up_and_wait; then
  log "back on $(read_var APP_IMAGE); $new_app is recorded as failed and will not be retried"
  exit 1
fi
die "the previous release is not healthy either: intervene by hand (data untouched)"
