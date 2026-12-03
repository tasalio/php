#!/usr/bin/env bash
# A fresh Laravel app in e2e/build/laravel, with this package from the working tree.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
APP="$ROOT/e2e/build/laravel"
rm -rf "$APP"
composer create-project --no-interaction --prefer-dist --quiet "laravel/laravel:^${LARAVEL_VERSION:-12}" "$APP"
cd "$APP"
composer config repositories.tasalio "{\"type\": \"path\", \"url\": \"$ROOT\", \"options\": {\"symlink\": true}}"
composer require --no-interaction --quiet 'tasalio/php:*@dev'
cp -R "$ROOT/e2e/apps/laravel/files/." "$APP/"
php artisan tasalio:install --key="$TASALIO_KEY" --no-interaction
cat >> .env <<ENV
LOG_CHANNEL=stack
QUEUE_CONNECTION=database
TASALIO_HOST=$TASALIO_HOST
TASALIO_ENABLED=true
TASALIO_TRACE_PROPAGATION_TARGETS=127.0.0.1
E2E_DOWNSTREAM=$E2E_DOWNSTREAM
E2E_HEARTBEAT=$E2E_HEARTBEAT
ENV
php artisan config:clear --quiet
