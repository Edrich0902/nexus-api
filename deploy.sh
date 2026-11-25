#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"

PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="${COMPOSER_BIN:-composer}"
BRANCH="${1:-main}"

echo "==> Deploying nexus-api ($BRANCH)"

cleanup() {
    "$PHP_BIN" artisan up >/dev/null 2>&1 || true
}
trap cleanup EXIT

"$PHP_BIN" artisan down --retry=60 || true

git fetch origin "$BRANCH"
git pull --ff-only origin "$BRANCH"

"$COMPOSER_BIN" install --no-dev --optimize-autoloader --no-interaction
"$PHP_BIN" artisan migrate --force
"$PHP_BIN" artisan optimize:clear
"$PHP_BIN" artisan optimize
"$PHP_BIN" artisan queue:restart

"$PHP_BIN" artisan up
trap - EXIT

echo "==> Deploy complete."
