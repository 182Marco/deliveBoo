#!/usr/bin/env bash
# Logical backup of the Foodsy database (MySQL 8.4, container `db`). Run ON THE VM, before every migration.
#   mysql_backup.sh      writes /srv/data/foodsy/backups/foodsy-<UTC time>.sql.gz and its .sha256
# - the root password is expanded INSIDE the container and handed to mysqldump in a private 600 option file that is
#   deleted on exit: it never appears on the host command line, in the process list or in a log;
# - a single consistent snapshot (--single-transaction, InnoDB), no table locks;
# - the dump is written under a temporary name, checked with gzip -t, and renamed only when it is complete;
# - nothing is ever deleted: retention is a decision of the owner.
# Restore is NOT automated (deploy/README.md, section Rollback): it needs the service stopped and a decision.
set -euo pipefail

tmp=""
die() {
  [[ -z "$tmp" ]] || rm -f "$tmp"
  echo "mysql_backup: $*" >&2
  exit 1
}

[[ $# -eq 0 ]] || die "takes no arguments"

ROOT="${FOODSY_ROOT:-/srv/foodsy}"
DATA="${FOODSY_DATA_DIR:-/srv/data/foodsy}"
COMPOSE_FILE="${FOODSY_COMPOSE_FILE:-$ROOT/docker-compose.prod.yml}"
ENV_FILE="${FOODSY_DEPLOY_ENV:-$ROOT/deploy.env}"
OUT_DIR="$DATA/backups"

[[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE not found"
[[ -d "$OUT_DIR" ]] || die "$OUT_DIR does not exist (prepare_dirs.sh)"

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
final="$OUT_DIR/foodsy-$stamp.sql.gz"
tmp="$OUT_DIR/.foodsy-$stamp.sql.gz.part"
[[ ! -e "$final" ]] || die "$final already exists: refusing to overwrite"

umask 077
# any exit before the rename removes the partial dump (after the rename the file is no longer $tmp: rm -f does nothing)
trap 'rm -f "$tmp"' EXIT

docker compose -p "${FOODSY_PROJECT:-foodsy}" -f "$COMPOSE_FILE" --env-file "$ENV_FILE" exec -T db \
  sh -c 'umask 077; cnf="$(mktemp)"; trap "rm -f \"\$cnf\"" EXIT; printf "[client]\npassword=%s\n" "$MYSQL_ROOT_PASSWORD" > "$cnf"; mysqldump --defaults-extra-file="$cnf" -uroot --single-transaction --routines --triggers --events --no-tablespaces --databases foodsy' \
  | gzip -9 > "$tmp"

gzip -t "$tmp" || die "the dump is not a valid gzip file: nothing kept"
size="$(wc -c < "$tmp" | tr -d ' ')"
(( size > 1024 )) || die "the dump is suspiciously small ($size bytes): nothing kept"
# the dump must contain the schema end marker that mysqldump writes last
gzip -dc "$tmp" | tail -n 5 | grep -q 'Dump completed' || die "the dump has no end marker: nothing kept"

mv "$tmp" "$final"
base="$(basename "$final")"
(
    cd "$OUT_DIR"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$base"
    else
        shasum -a 256 "$base"
    fi
) > "$final.sha256"
echo "backup ok: $final ($size bytes); checksum in $final.sha256"
