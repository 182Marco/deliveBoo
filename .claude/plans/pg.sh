#!/usr/bin/env bash
# usage: .claude/plans/pg.sh <command...>
# Runs a command in the dev image (PHP 8.4 + pdo_pgsql) against the isolated PostgreSQL of the compose project foodsy-pg
# (own network and volumes: never the MySQL of the normal project, never the running foodsy-* containers).
# The bind mount of the repo is ~100x slower than local disk on macOS, so the sources are copied (tar) into the named
# volume foodsy-pg-src before every run; vendor/ lives in foodsy-pg-vendor. Edit on the host, run here.
# MySQL check: docker run -d --name foodsy-pg-mysql --network foodsy-pg_default -e MYSQL_DATABASE=foodsy_test -e MYSQL_ROOT_PASSWORD=root_pw mysql:8.0, then
# DB_CONNECTION=mysql DB_HOST=foodsy-pg-mysql DB_PORT=3306 DB_USERNAME=root DB_PASSWORD=root_pw PGDB=foodsy_test .claude/plans/pg.sh ...
# PGDB=name picks the database (default foodsy). NOSYNC=1 skips the copy.
cd "$(dirname "$0")/../.." || exit 1
IMG=deliveboo-php84
NET=foodsy-pg_default
if [ -z "$NOSYNC" ]; then
  tar c --exclude=./vendor --exclude=./.git --exclude=./node_modules --exclude=./public/build --exclude=./.DS_Store . \
    | docker run --rm -i -v foodsy-pg-src:/app -v foodsy-pg-vendor:/app/vendor "$IMG" sh -c 'cd /app && tar x --overwrite 2>/dev/null; [ -f .env ] || cp .env.example .env; mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache' || exit 1
fi
docker run --rm -t --network "$NET" -v foodsy-pg-src:/app -v foodsy-pg-vendor:/app/vendor -w /app \
  -e APP_KEY="base64:$(printf 'a%.0s' {1..43})=" -e APP_ENV="${APP_ENV:-local}" -e COMPOSER_ROOT_VERSION=1.0.0 -e COMPOSER_ALLOW_SUPERUSER=1 \
  -e DB_CONNECTION="${DB_CONNECTION:-pgsql}" -e DB_HOST="${DB_HOST:-pg}" -e DB_PORT="${DB_PORT:-5432}" -e DB_DATABASE="${PGDB:-foodsy}" -e DB_USERNAME="${DB_USERNAME:-foodsy}" -e DB_PASSWORD="${DB_PASSWORD:-foodsy_pg}" \
  -e DB_AGENT_USERNAME=foodsy_agent -e DB_AGENT_PASSWORD="${DB_AGENT_PASSWORD:-foodsy_agent_test}" -e AGENT_CTX_SECRET="${AGENT_CTX_SECRET:-test-only-agent-context-secret-0123456789abcdef}" -e AGENT_ENABLED=true ${OPENAI_API_KEY:+-e OPENAI_API_KEY} ${AGENT_LLM_DRIVER:+-e AGENT_LLM_DRIVER} ${AGENT_MODEL:+-e AGENT_MODEL} ${AGENT_UPDATE_FIXTURES:+-e AGENT_UPDATE_FIXTURES=$AGENT_UPDATE_FIXTURES} ${SEED_PROFILE:+-e SEED_PROFILE=$SEED_PROFILE} ${SEED_AS_OF:+-e SEED_AS_OF=$SEED_AS_OF} \
  "$IMG" "$@"
