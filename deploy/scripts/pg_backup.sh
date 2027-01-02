#!/usr/bin/env bash
# Logical backup of the Foodsy PostgreSQL database (container `pg`). Run ON THE VM: by foodsy-pgbackup.timer every day,
# and by hand before every migration or release that touches the schema.
#   pg_backup.sh                          writes $DATA/backups/foodsy-pg-<UTC>.dump and its .sha256
#   pg_backup.sh --prune-days N           after a good backup, removes foodsy-pg-*.dump (and .sha256) older than N days,
#                                         but never the newest 3 and never anything else (MySQL dumps are not touched)
# - pg_dump custom format (-Fc, compressed, restorable with pg_restore, one consistent snapshot, no locks that stop writers);
# - written under a temporary name, checked with `pg_restore --list` (the archive must be readable end to end) and renamed
#   only when complete; the checksum is written last;
# - the archive keeps the owner of every object (the views of the schema `agent` are only safe under their own roles): restore it with
#   pg_restore_live.sh, never with `pg_restore --no-owner`;
# - the superuser socket inside the container is used: no password on any command line.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib_foodsy.sh
source "$HERE/lib_foodsy.sh"

PRUNE_DAYS=""
case "${1:-}" in
  "") ;;
  --prune-days)
    PRUNE_DAYS="${2:-}"
    if ! [[ "$PRUNE_DAYS" =~ ^[0-9]+$ ]] || (( PRUNE_DAYS < 7 )); then die "--prune-days needs a number of days, at least 7"; fi
    ;;
  *) die "usage: $0 [--prune-days N]" ;;
esac

[[ -f "$COMPOSE_FILE" ]] || die "$COMPOSE_FILE not found"
[[ -d "$BACKUP_DIR" ]] || die "$BACKUP_DIR does not exist (prepare_dirs.sh)"

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
final="$BACKUP_DIR/foodsy-pg-$stamp.dump"
tmp="$BACKUP_DIR/.foodsy-pg-$stamp.dump.part"
[[ ! -e "$final" ]] || die "$final already exists: refusing to overwrite"

umask 077
trap 'rm -f "$tmp"' EXIT

pg_exec pg_dump -U foodsy_admin -Fc -Z 6 foodsy > "$tmp"

size="$(wc -c < "$tmp" | tr -d ' ')"
(( size > 4096 )) || die "the dump is suspiciously small ($size bytes): nothing kept"
tables="$(pg_exec pg_restore --list < "$tmp" | grep -c ' TABLE DATA ' || true)"
(( tables >= 20 )) || die "the archive lists only $tables tables with data: nothing kept"

mv "$tmp" "$final"
base="$(basename "$final")"
( cd "$BACKUP_DIR" && sha256_of "$base" ) > "$final.sha256"
log "backup ok: $final ($size bytes, $tables tables); checksum in $final.sha256"

if [[ -n "$PRUNE_DAYS" ]]; then
  # newest first; the 3 newest are always kept; only files of this script's pattern are candidates
  mapfile -t all < <(find "$BACKUP_DIR" -maxdepth 1 -name 'foodsy-pg-*.dump' -printf '%T@ %p\n' 2>/dev/null | sort -rn | cut -d' ' -f2-)
  for ((i = 3; i < ${#all[@]}; i++)); do
    f="${all[$i]}"
    if [[ -n "$(find "$f" -mtime +"$PRUNE_DAYS" -print 2>/dev/null)" ]]; then
      rm -f -- "$f" "$f.sha256"
      log "pruned $(basename "$f") (older than $PRUNE_DAYS days)"
    fi
  done
fi
