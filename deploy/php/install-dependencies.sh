#!/bin/sh
# Shared by the Laravel web and operator build stages. No application secrets,
# database creation, migrations, route caches or installers during the build.
set -eu

if [ -f /run/secrets/composer_ca ]; then
    export COMPOSER_CAFILE=/run/secrets/composer_ca
fi
export COMPOSER_ALLOW_SUPERUSER=1
mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
php /usr/local/bin/composer.phar validate --strict
php /usr/local/bin/composer.phar install --no-dev --prefer-dist --no-interaction --no-progress --no-plugins
php /usr/local/bin/composer.phar check-platform-reqs --no-dev
