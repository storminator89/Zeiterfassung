#!/bin/sh
# PHP 8.6's Debian images can omit mbstring. The native application has no
# Composer autoloader and both applications need the full UTF-8 implementation.
set -eu

if ! php -r 'exit(extension_loaded("mbstring") ? 0 : 1);'; then
    apt-get update
    apt-get install -y --no-install-recommends libonig-dev libonig5
    docker-php-ext-install -j2 mbstring
    apt-get purge -y libonig-dev
    rm -rf /var/lib/apt/lists/*
fi

php -r '
    if (!extension_loaded("mbstring") || !function_exists("mb_split")
        || mb_strtolower("BÜRO", "UTF-8") !== "büro"
        || !extension_loaded("pdo_sqlite") || !extension_loaded("sqlite3")) {
        throw new RuntimeException("Required Chrono PHP extensions are missing.");
    }
'
