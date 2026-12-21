#!/usr/bin/env bash
# Installs (or repairs) the release machinery on the VM from a checkout of the repository at the approved commit:
#   pull_release.sh, foodsy_compose.sh   -> /srv/foodsy/            (755)
#   release_manifest.py                  -> /srv/foodsy/            (644, the validator: installed by hand, never by a release)
#   foodsy-release.{service,timer}       -> /etc/systemd/system/    (644), daemon-reload, ENABLE and start the timer
# Without --apply it only prints what it would do. It does NOT touch deploy.env, .env, pg.env, the compose file, containers,
# images, volumes or the database. A missing or stopped timer is exactly what this script puts right.
# Under --apply it takes the release lock (waits for a running deploy, never swaps the script under it), refuses a checkout with
# local changes in deploy/ (what is installed must be what was reviewed and tested; FOODSY_REQUIRE_CLEAN=0 to override), copies
# the scripts BEFORE the units, checks every installed file against its source, and restarts the timer so changed timings apply.
#   sudo ./install_release_units.sh            # dry run
#   sudo ./install_release_units.sh --apply
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_HOST="$HERE/../host"
STATE_DIR="${FOODSY_STATE_DIR:-/srv/foodsy}"
UNIT_DIR="${FOODSY_UNIT_DIR:-/etc/systemd/system}"
SYSTEMCTL="${FOODSY_SYSTEMCTL:-systemctl}"
LOCK_FILE="${FOODSY_LOCK_FILE:-/run/foodsy-release.lock}"
LOCK_WAIT="${FOODSY_LOCK_WAIT:-900}"
APPLY=0
case "${1:-}" in "") ;; --apply) APPLY=1 ;; *) echo "usage: $0 [--apply]" >&2; exit 1 ;; esac

log() { printf '%s install_release_units: %s\n' "$(date -u +%FT%TZ)" "$*"; }
die() { log "ERROR: $*" >&2; exit 1; }
do_it() { if [[ $APPLY == 1 ]]; then "$@"; else log "would run: $*"; fi; }

for f in pull_release.sh foodsy_compose.sh release_manifest.py; do [[ -f "$HERE/$f" ]] || die "$HERE/$f is missing"; done
for f in foodsy-release.service foodsy-release.timer; do [[ -f "$REPO_HOST/$f" ]] || die "$REPO_HOST/$f is missing"; done
[[ -d "$STATE_DIR" ]] || die "$STATE_DIR does not exist (is this the Foodsy VM?)"
bash -n "$HERE/pull_release.sh" || die "pull_release.sh has a syntax error"
bash -n "$HERE/foodsy_compose.sh" || die "foodsy_compose.sh has a syntax error"
# parse only: py_compile would write a __pycache__ into the checkout, even in a dry run
python3 -c 'import ast, sys; ast.parse(open(sys.argv[1]).read())' "$HERE/release_manifest.py" || die "release_manifest.py does not parse"

if [[ "${FOODSY_REQUIRE_CLEAN:-1}" == 1 ]] && command -v git >/dev/null 2>&1 && git -C "$HERE" rev-parse --git-dir >/dev/null 2>&1; then
  dirty="$(git -C "$HERE" status --porcelain -- "$HERE/.." 2>/dev/null || true)"
  [[ -z "$dirty" ]] || die "the checkout has local changes in deploy/: install only reviewed, committed code (FOODSY_REQUIRE_CLEAN=0 to override)"
  log "installing commit $(git -C "$HERE" rev-parse HEAD)"
fi

if [[ $APPLY == 1 ]]; then
  exec 9>"$LOCK_FILE"
  flock -w "$LOCK_WAIT" 9 || die "a release or another operation holds $LOCK_FILE after ${LOCK_WAIT}s: nothing installed"
fi

# the files are copied next to the destination first, then renamed: a running pull_release.sh is never overwritten in place
put() { # src dst mode
  do_it install -m "$3" "$1" "$2.new"
  do_it mv "$2.new" "$2"
}
put "$HERE/pull_release.sh" "$STATE_DIR/pull_release.sh" 0755
put "$HERE/foodsy_compose.sh" "$STATE_DIR/foodsy_compose.sh" 0755
put "$HERE/release_manifest.py" "$STATE_DIR/release_manifest.py" 0644
put "$REPO_HOST/foodsy-release.service" "$UNIT_DIR/foodsy-release.service" 0644
put "$REPO_HOST/foodsy-release.timer" "$UNIT_DIR/foodsy-release.timer" 0644
do_it "$SYSTEMCTL" daemon-reload
do_it "$SYSTEMCTL" enable foodsy-release.timer
# restart (not just start): an already active timer keeps the old schedule until it is restarted
do_it "$SYSTEMCTL" restart foodsy-release.timer

if [[ $APPLY == 1 ]]; then
  for pair in "pull_release.sh:$STATE_DIR/pull_release.sh" "foodsy_compose.sh:$STATE_DIR/foodsy_compose.sh" "release_manifest.py:$STATE_DIR/release_manifest.py"; do
    cmp -s "$HERE/${pair%%:*}" "${pair#*:}" || die "${pair#*:} differs from its source after the copy"
  done
  for name in foodsy-release.service foodsy-release.timer; do
    cmp -s "$REPO_HOST/$name" "$UNIT_DIR/$name" || die "$UNIT_DIR/$name differs from its source after the copy"
  done
  log "installed files checked against the checkout (sha256: $(sha256sum "$STATE_DIR/pull_release.sh" 2>/dev/null | cut -c1-16 || echo n/a))"
  enabled="$("$SYSTEMCTL" is-enabled foodsy-release.timer 2>&1 || true)"
  active="$("$SYSTEMCTL" is-active foodsy-release.timer 2>&1 || true)"
  log "foodsy-release.timer: enabled=$enabled active=$active"
  [[ "$enabled" == enabled && "$active" == active ]] || die "the timer is not enabled and active: see \`systemctl status foodsy-release.timer\`"
  "$SYSTEMCTL" list-timers foodsy-release.timer --no-pager || true
  log "done. A release is picked up within 5 minutes; pause deploys with: touch $STATE_DIR/MAINTENANCE"
else
  log "dry run: nothing was changed. Repeat with --apply."
fi
