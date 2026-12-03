#!/usr/bin/env bash
# Logs the Northflank CLI in with the token of the GitHub environment and checks that it worked.
# The CLI 0.16.0 exits 0 even when the login fails (empty or wrong token): without this check the next step fails
# later with "No CLI context present". The context is saved in $HOME/.northflank/config.json, which the next
# steps of the same job read. The token comes only from NF_TOKEN (a secret, masked by GitHub) and is never printed.
set -euo pipefail

missing=()
for name in NF_TOKEN NF_PROJECT NF_SERVICE; do
    [ -n "${!name:-}" ] || missing+=("$name")
done
if [ ${#missing[@]} -gt 0 ]; then
    echo "::error::Empty in this job: ${missing[*]}. Set the secret NORTHFLANK_TOKEN and the variables NF_PROJECT, NF_SERVICE (and NF_ADDON for deploy) in the GitHub environment '${NF_ENVIRONMENT:-?}'."
    exit 1
fi

northflank login --token-login --name foodsy --token "$NF_TOKEN" < /dev/null > /dev/null 2>&1 || true
if ! jq -e '.current == "foodsy"' "$HOME/.northflank/config.json" > /dev/null 2>&1; then
    echo "::error::Northflank login failed: the token is not valid (or has expired)."
    exit 1
fi
# the token can see the service (read only)
if ! northflank get service --project "$NF_PROJECT" --service "$NF_SERVICE" --output json < /dev/null 2>/dev/null | jq -e '.id' > /dev/null; then
    echo "::error::The token cannot read the service ${NF_SERVICE} in project ${NF_PROJECT}."
    exit 1
fi
echo "Northflank CLI logged in."
