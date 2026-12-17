#!/usr/bin/env bash
# Deploy the Foodsy application on the VM, pinned by digest. Entry point used by pull_release.sh:
#   scripts/deploy_remote.sh --digest APP_REF LABEL
# Pulls the digest, writes APP_IMAGE to $ROOT/deploy.env, `up -d` the compose project `foodsy` (app + db), waits for the
# public home page through the edge proxy. On failure it starts the last healthy digest again (no pull, no data touched).
# Never: `down`, `down -v`, `docker rm`, volume or image removal, migrations, seeds, demo installs. The data are on the Volume.
set -euo pipefail

[[ "${1:-}" == "--digest" && $# -eq 3 ]] || { echo "usage: DOMAIN=... $0 --digest APP_REF LABEL" >&2; exit 2; }
APP_REF="$2"
LABEL="$3"
[[ "$APP_REF" =~ ^ghcr\.io/[a-z0-9._/-]+@sha256:[0-9a-f]{64}$ ]] || { echo "APP_REF is not a ghcr digest reference" >&2; exit 2; }
[[ "$LABEL" =~ ^[A-Za-z0-9._-]+$ ]] || { echo "invalid label" >&2; exit 2; }
: "${DOMAIN:?set DOMAIN, the public host name of Foodsy served by the edge proxy}"

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STATE_DIR="$ROOT/state"
CURRENT="$STATE_DIR/current.env"
DEPLOY_ENV="$ROOT/deploy.env"                 # non-secret: the image digest and the label, rewritten at each release
SECRETS_ENV="$ROOT/config/compose.env"        # secrets of the database, root-only (600), never rewritten by a release
ATTEMPTS="${HEALTH_ATTEMPTS:-30}"
SLEEP_SECONDS="${HEALTH_SLEEP:-10}"
HEALTH_URL="${HEALTH_URL:-https://$DOMAIN/}"
mkdir -p "$STATE_DIR"

compose() {
  docker compose --project-directory "$APP_DIR" -f "$APP_DIR/docker-compose.prod.yml" \
    --env-file "$SECRETS_ENV" --env-file "$DEPLOY_ENV" "$@"
}

pull_digest() {
  local ref="$1" out
  docker pull "$ref" >/dev/null
  out="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$ref" 2>/dev/null || true)"
  grep -qxF "$ref" <<< "$out" || { echo "digest $ref not reported by Docker: refusing to deploy" >&2; return 1; }
  printf '%s' "$ref"
}

write_env() {
  local tmp
  tmp="$(mktemp "$ROOT/.deploy.env.XXXXXX")"
  printf 'APP_TAG=%s\nFOODSY_IMAGE=%s\n' "$2" "$1" > "$tmp"
  chmod 644 "$tmp"
  mv "$tmp" "$DEPLOY_ENV"
}

healthy() {
  local i
  for ((i = 1; i <= ATTEMPTS; i++)); do
    if curl -fsS -o /dev/null --max-time 10 "$HEALTH_URL"; then return 0; fi
    echo "waiting for the site ($i/$ATTEMPTS)"
    sleep "$SLEEP_SECONDS"
  done
  return 1
}

last_good() { [[ -f "$CURRENT" ]] && sed -n "s/^$1=//p" "$CURRENT" || true; }

[[ -f "$SECRETS_ENV" ]] || { echo "$SECRETS_ENV missing: the database secrets must be written there (600) before the first deploy" >&2; exit 1; }
PREVIOUS_IMAGE="$(last_good APP_IMAGE)"
PREVIOUS_LABEL="$(last_good TAG)"
echo "deploying $LABEL (last healthy: ${PREVIOUS_LABEL:-none})"

if NEW="$(pull_digest "$APP_REF")" && write_env "$NEW" "$LABEL" && compose up -d --remove-orphans && healthy; then
  tmp="$(mktemp "$STATE_DIR/.current.XXXXXX")"
  printf 'TAG=%s\nAPP_IMAGE=%s\n' "$LABEL" "$NEW" > "$tmp"
  mv "$tmp" "$CURRENT"
  echo "deploy ok: $LABEL ($NEW)"
  exit 0
fi

echo "deploy of $LABEL did not become healthy" >&2
if [[ -n "$PREVIOUS_IMAGE" ]]; then
  echo "rolling back to $PREVIOUS_LABEL by digest" >&2
  write_env "$PREVIOUS_IMAGE" "$PREVIOUS_LABEL"
  if compose up -d --remove-orphans && healthy; then
    echo "rollback ok: $PREVIOUS_LABEL is serving again" >&2
  else
    echo "rollback to $PREVIOUS_LABEL did not become healthy: check the VM with docker compose ps" >&2
  fi
else
  echo "no earlier healthy deploy to roll back to" >&2
fi
exit 1
