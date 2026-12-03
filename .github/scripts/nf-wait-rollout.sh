#!/usr/bin/env bash
# Waits (up to 25 minutes) until the Northflank service runs the given commit: build finished and container rolled out.
set -uo pipefail
sha="$1"
for _ in $(seq 1 100); do
    running="$(northflank get service --project "$NF_PROJECT" --service "$NF_SERVICE" --output json 2>/dev/null \
        | grep -o '"sha": *"[0-9a-f]\{40\}"' | head -n 1 | grep -o '[0-9a-f]\{40\}')"
    if [ "$running" = "$sha" ] && .github/scripts/nf-artisan.sh about --only=environment > /dev/null 2>&1; then
        echo "Service runs ${sha:0:7}."
        exit 0
    fi
    sleep 15
done
echo "::error::The service did not roll out ${sha:0:7} in time."
exit 1
