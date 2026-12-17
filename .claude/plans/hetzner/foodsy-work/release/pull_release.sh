#!/usr/bin/env bash
# Pull-based release check of Foodsy, run by the timer on the VM (systemd/foodsy-release.timer).
# Read-only credentials: the VM pulls the release image and deploys the digest it names. Nothing comes in over SSH,
# nothing is pushed from the VM, no GitHub repository is touched. Independent of NetflixScout: own root, own state, own
# compose project, own timer. A Foodsy deploy never restarts NetflixScout and the reverse.
#
# Steps: lock; pull the release image; read /bundle out of it; validate release.json with $ROOT/bin/release_manifest.py
# (the copy on the VM, not the one in the release); nothing to do if the digest is running or already failed; install the
# bundle's deploy files; deploy the digest (deploy_remote.sh rolls back by itself if it does not answer).
set -euo pipefail

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
RELEASE_IMAGE="${RELEASE_IMAGE:-ghcr.io/182marco/foodsy-release:prod}"
APP_DIR="$ROOT/app"
STATE_DIR="$ROOT/state"
VALIDATOR="${RELEASE_VALIDATOR:-$ROOT/bin/release_manifest.py}"
CURRENT="$STATE_DIR/current.env"
FAILED="$STATE_DIR/failed.env"

log() { echo "$(date -u +%FT%TZ) pull_release: $*"; }
die() { log "error: $*" >&2; exit 1; }

mkdir -p "$STATE_DIR"
exec 9> "$STATE_DIR/pull.lock"
flock -n 9 || { log "another check is running: nothing to do"; exit 0; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

docker pull "$RELEASE_IMAGE" > /dev/null || die "cannot pull the release image: nothing changed"
CID="$(docker create "$RELEASE_IMAGE" /bundle)"
docker cp "$CID:/bundle/." "$WORK/bundle" > /dev/null || { docker rm "$CID" > /dev/null; die "cannot read the bundle"; }
docker rm "$CID" > /dev/null

[[ -f "$WORK/bundle/release.json" ]] || die "the release has no release.json"
REFS="$(python3 "$VALIDATOR" validate "$WORK/bundle/release.json")" || die "release manifest rejected by $VALIDATOR"
APP_REF="$(sed -n 1p <<< "$REFS")"
COMMIT="$(sed -n 2p <<< "$REFS")"

running="$([[ -f "$CURRENT" ]] && sed -n 's/^APP_IMAGE=//p' "$CURRENT" || true)"
if [[ "$APP_REF" == "$running" ]]; then
  log "up to date: $COMMIT is running"
  exit 0
fi
if [[ -f "$FAILED" ]] && [[ "$APP_REF" == "$(sed -n 's/^APP_IMAGE=//p' "$FAILED")" ]]; then
  log "this release already failed: waiting for a new one"
  exit 0
fi

DOMAIN="${DOMAIN:?set DOMAIN in the timer environment}"
mkdir -p "$APP_DIR/scripts"
for file in docker-compose.prod.yml scripts/deploy_remote.sh; do
  [[ -f "$WORK/bundle/$file" ]] || die "the release lacks $file"
  install -m 644 "$WORK/bundle/$file" "$APP_DIR/$file.new"
  mv "$APP_DIR/$file.new" "$APP_DIR/$file"
done
chmod 755 "$APP_DIR/scripts/deploy_remote.sh"

log "deploying $COMMIT"
if DOMAIN="$DOMAIN" "$APP_DIR/scripts/deploy_remote.sh" --digest "$APP_REF" "sha-${COMMIT:0:12}"; then
  rm -f "$FAILED"
  log "deployed $COMMIT"
else
  printf 'APP_IMAGE=%s\nCOMMIT=%s\n' "$APP_REF" "$COMMIT" > "$FAILED"
  die "release $COMMIT did not become healthy: the previous digest was restored by deploy_remote.sh"
fi
