#!/usr/bin/env bash
# Waits (up to 25 minutes) until the Northflank service runs the given commit: build finished and container rolled out.
set -uo pipefail
sha="$1"
for _ in $(seq 1 100); do
    json="$(northflank get service --project "$NF_PROJECT" --service "$NF_SERVICE" --output json 2>/dev/null)"
    running="$(printf '%s' "$json" | jq -r '.deployment.internal.deployedSHA // empty')"
    deployed="$(printf '%s' "$json" | jq -r '.status.deployment.status // empty')"
    if [ "$running" = "$sha" ] && [ "$deployed" = "COMPLETED" ] && .github/scripts/nf-artisan.sh about --only=environment > /dev/null 2>&1; then
        echo "Service runs ${sha:0:7}."
        exit 0
    fi
    sleep 15
done
echo "::error::The service did not roll out ${sha:0:7} in time."
exit 1
