#!/usr/bin/env bash
# Prepares the Foodsy directories on the data Volume. DRY RUN by default: prints what it would do, changes nothing.
#   prepare_dirs.sh                 dry run
#   prepare_dirs.sh --apply         creates the directories that are missing; sets the owner of storage/ only
# Ownership: storage/ goes to uid 33 (www-data of the php:8.4-apache image). mysql/ and postgres/ are left to the database images, which
# initialise them themselves at the first start; backups/ belongs to the operator.
# Never formats, never mounts, never deletes. Refuses when the data root is not a mount point (the Volume is not mounted).
set -euo pipefail

DATA="${FOODSY_DATA_DIR:-/srv/data/foodsy}"
DATA_MOUNT="${FOODSY_DATA_MOUNT:-/srv/data}"
MOUNTPOINT_CMD="${MOUNTPOINT_CMD:-mountpoint -q}"
CHOWN_CMD="${CHOWN_CMD:-chown}"
APPLY=0

case "${1:-}" in
  "") ;;
  --apply) APPLY=1 ;;
  *) echo "usage: $0 [--apply]" >&2; exit 2 ;;
esac
[[ $# -le 1 ]] || { echo "usage: $0 [--apply]" >&2; exit 2; }

if ! $MOUNTPOINT_CMD "$DATA_MOUNT"; then
  echo "refusing: $DATA_MOUNT is not a mount point (the Volume is not mounted)" >&2
  exit 1
fi

for dir in mysql postgres storage backups; do
  path="$DATA/$dir"
  if [[ -e "$path" ]]; then
    echo "exists:  $path"
  elif (( APPLY )); then
    mkdir -p "$path"
    echo "created: $path"
  else
    echo "would create: $path"
  fi
done

if (( APPLY )); then
  $CHOWN_CMD 33:33 "$DATA/storage"
  chmod 775 "$DATA/storage"
  echo "owner set on $DATA/storage only: 33:33, mode 775"
else
  echo "would set: $DATA/storage owned by 33:33, mode 775 (only this directory)"
fi
