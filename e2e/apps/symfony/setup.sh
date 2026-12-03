#!/usr/bin/env bash
# A fresh Symfony app in e2e/build/symfony, with this package from the working tree, set up the
# way the Flex recipe in recipe/ sets it up.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../../.." && pwd)
APP="$ROOT/e2e/build/symfony"
rm -rf "$APP"
composer create-project --no-interaction --prefer-dist --quiet "symfony/skeleton:${SYMFONY_VERSION:-7.4}.*" "$APP"
cd "$APP"
composer config extra.symfony.allow-contrib true
composer require --no-interaction --quiet symfony/monolog-bundle symfony/http-client symfony/messenger symfony/doctrine-messenger \
  symfony/scheduler symfony/security-bundle doctrine/doctrine-bundle doctrine/orm 'doctrine/dbal:^4'
composer config repositories.tasalio "{\"type\": \"path\", \"url\": \"$ROOT\", \"options\": {\"symlink\": true}}"
composer require --no-interaction --quiet 'tasalio/php:*@dev'

perl -0pi -e 's/\];\s*$/    Tasalio\\Symfony\\TasalioBundle::class => [\x27all\x27 => true],\n];\n/' config/bundles.php
cp -R "$ROOT/recipe/config/." config/
cp -R "$ROOT/e2e/apps/symfony/files/." "$APP/"
cat >> .env.local <<ENV
APP_ENV=prod
APP_DEBUG=0
TASALIO_KEY=$TASALIO_KEY
TASALIO_HOST=$TASALIO_HOST
E2E_DOWNSTREAM=$E2E_DOWNSTREAM
E2E_HEARTBEAT=$E2E_HEARTBEAT
DATABASE_URL="sqlite:///%kernel.project_dir%/var/data.db"
MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=1
ENV
php bin/console cache:clear --quiet
