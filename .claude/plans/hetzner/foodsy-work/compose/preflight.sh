#!/usr/bin/env bash
# Preflight di Foodsy prima di `docker compose up` in produzione. Non avvia nulla, non stampa mai i valori dei segreti.
# Esce con 1 al primo controllo fallito. Usato da deploy/rollback (vedi ROLLBACK_AND_DATA.md).
set -euo pipefail

fail() { echo "preflight FAIL: $*" >&2; exit 1; }

# 1) immagine per digest: un tag (anche :latest) non è accettato
[[ "${FOODSY_IMAGE:-}" =~ ^ghcr\.io/[a-z0-9._/-]+@sha256:[0-9a-f]{64}$ ]] \
  || fail "FOODSY_IMAGE must be ghcr.io/<owner>/<repo>@sha256:<64 hex>; a tag is refused"

# 2) segreti di database presenti e di lunghezza ragionevole (il valore non viene mai stampato)
for var in MYSQL_ROOT_PASSWORD MYSQL_PASSWORD; do
  value="${!var:-}"
  [[ -n "$value" ]] || fail "$var is empty"
  (( ${#value} >= 16 )) || fail "$var is shorter than 16 characters"
done
[[ "${MYSQL_ROOT_PASSWORD:-}" != "${MYSQL_PASSWORD:-}" ]] || fail "root and application passwords must differ"

# 3) .env dell'app: esiste e non è leggibile da gruppo o altri
env_file="${FOODSY_ENV_FILE:-/srv/foodsy/config/.env}"
[[ -f "$env_file" ]] || fail "env file $env_file does not exist"
if mode="$(stat -c %a "$env_file" 2>/dev/null)"; then :; else mode="$(stat -f %Lp "$env_file")"; fi
(( (8#$mode & 077) == 0 )) || fail "env file $env_file is readable by group or others (mode $mode): use 600"

# 4) radice dati: deve già esistere (il Volume è montato dall'agente). Nessuna creazione silenziosa.
data_dir="${FOODSY_DATA_DIR:-/srv/data/foodsy}"
[[ -d "$data_dir" ]] || fail "data directory $data_dir does not exist: mount the Volume first, never let compose create it"

# 5) storage/ dell'app appartiene a uid 33 (www-data) se esiste; nessuna altra directory del Volume viene toccata
if [[ -d "$data_dir/storage" ]]; then
  owner="$(stat -c %u "$data_dir/storage" 2>/dev/null || stat -f %u "$data_dir/storage")"
  [[ "$owner" == "33" ]] || fail "$data_dir/storage is owned by uid $owner, expected 33 (www-data): run prepare_dirs.sh --apply"
fi

echo "preflight ok"
