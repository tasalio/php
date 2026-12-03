#!/usr/bin/env bash
# Usage: e2e/run.sh laravel|symfony
# Builds a fresh app, drives a request that tracks, logs, queries, calls out and queues a job, one
# that throws, a worker and the scheduler, then checks what reached the spec's mock ingest.
set -euo pipefail
FRAMEWORK=$1
ROOT=$(cd "$(dirname "$0")/.." && pwd)
INGEST_PORT=${INGEST_PORT:-4318}
APP_PORT=${APP_PORT:-8765}
export TASALIO_KEY=tsl_sk_e2e
export TASALIO_HOST=http://127.0.0.1:$INGEST_PORT
export E2E_DOWNSTREAM=http://127.0.0.1:$INGEST_PORT/downstream
export E2E_HEARTBEAT=0123456789abcdef0123456789abcdef

# A copy of the spec's mock-ingest/server.mjs; CI checks it still matches.
node "$ROOT/e2e/mock-ingest.mjs" "$INGEST_PORT" > /dev/null &
PIDS=$!
trap 'kill $PIDS 2>/dev/null || true' EXIT

"$ROOT/e2e/apps/$FRAMEWORK/setup.sh"
APP="$ROOT/e2e/build/$FRAMEWORK"
cd "$APP"
curl -s -X POST "http://127.0.0.1:$INGEST_PORT/__reset" > /dev/null

php -S "127.0.0.1:$APP_PORT" -t public public/index.php > "$ROOT/e2e/build/$FRAMEWORK-server.log" 2>&1 &
PIDS="$PIDS $!"
sleep 2

[ "$(curl -s -H 'baggage: tasalio.device_id=e2e-device,tasalio.session_id=e2e-session' "http://127.0.0.1:$APP_PORT/e2e/users/7")" = ok ] || { echo "the e2e route did not answer ok"; tail -20 "$ROOT/e2e/build/$FRAMEWORK-server.log"; exit 1; }
curl -s -o /dev/null -H 'baggage: tasalio.device_id=e2e-device' "http://127.0.0.1:$APP_PORT/e2e/boom"

if [ "$FRAMEWORK" = laravel ]; then
  php artisan queue:work --once --stop-when-empty --quiet
  php artisan schedule:run --quiet
else
  php bin/console messenger:consume async --limit=1 --time-limit=20 --quiet
  php bin/console messenger:consume scheduler_e2e --limit=1 --time-limit=20 --quiet
fi
sleep 1

node "$ROOT/e2e/check.mjs" "$FRAMEWORK" "http://127.0.0.1:$INGEST_PORT"
