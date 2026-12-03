#!/usr/bin/env bash
# Runs "php artisan <args>" inside the running Northflank service and exits with Artisan's exit code
# (the CLI does not pass it on: the command prints a marker line that is read back here).
# Needs NF_PROJECT and NF_SERVICE; the CLI is already logged in with the token of the GitHub environment.
# Prints only what Artisan prints: the demo commands print counts and durations, never data (public logs).
set -uo pipefail

args="$(printf '%q ' "$@")"
out="$(northflank exec service --project "$NF_PROJECT" --service "$NF_SERVICE" --quiet \
    --shell-cmd 'bash -c' --cmd "cd /var/www/html && php artisan ${args} 2>&1; echo \"__foodsy_exit=\$?\"" 2>&1)"
status=$?
printf '%s\n' "$out" | grep -v '^__foodsy_exit='
code="$(printf '%s\n' "$out" | sed -n 's/^__foodsy_exit=\([0-9]*\).*/\1/p' | tail -n 1)"
if [ -z "$code" ]; then
    echo "::error::The command did not run in the service (northflank exit ${status})."
    exit 1
fi
exit "$code"
