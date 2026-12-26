# syntax=docker/dockerfile:1
# Explicit operator/candidate image; the root Dockerfile is the Laravel web default.
FROM php:8.6.1-apache-trixie@sha256:e3165d36189834070b41574d388dbd831cc5ecfefe0e925e2bcc49dfdf42fca5 AS runtime
RUN --mount=type=bind,source=deploy/php/install-mbstring.sh,target=/install-mbstring.sh sh /install-mbstring.sh

FROM runtime AS dependencies
WORKDIR /opt/chrono/framework
ENV APP_ENV=production APP_DEBUG=false \
    FRAMEWORK_FRESH_WEB_ENABLED=false \
    FRAMEWORK_CHRONO_READ_ENABLED=false FRAMEWORK_CHRONO_WRITE_ENABLED=false
# Official Composer release, hash from https://getcomposer.org/download/.
ADD --checksum=sha256:564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de https://getcomposer.org/download/2.11.4/composer.phar /usr/local/bin/composer.phar
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY framework/ /opt/chrono/framework/
COPY lib/ /opt/chrono/lib/
COPY languages/ /opt/chrono/languages/
COPY docs/framework/schema-map.json /opt/chrono/docs/framework/schema-map.json
COPY LICENSE /opt/chrono/LICENSE
# Only maintained Composer autoload/package discovery hooks. No .env, keys,
# migration, seed, database or configuration/route-cache creation.
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && COMPOSER_ALLOW_SUPERUSER=1 php /usr/local/bin/composer.phar validate --strict \
    && COMPOSER_ALLOW_SUPERUSER=1 php /usr/local/bin/composer.phar install --no-dev --prefer-dist --no-interaction --no-progress --no-plugins \
    && php /usr/local/bin/composer.phar check-platform-reqs --no-dev

FROM runtime
WORKDIR /opt/chrono/framework
ENV APP_ENV=production APP_DEBUG=false \
    FRAMEWORK_FRESH_WEB_ENABLED=false \
    FRAMEWORK_CHRONO_READ_ENABLED=false FRAMEWORK_CHRONO_WRITE_ENABLED=false
COPY --from=dependencies /opt/chrono/ /opt/chrono/
COPY deploy/laravel/apache.conf /etc/apache2/sites-available/chrono-laravel.conf
COPY deploy/laravel/php.ini /usr/local/etc/php/conf.d/chrono-laravel.ini
COPY --chmod=0555 deploy/laravel/web-entrypoint.sh /usr/local/bin/chrono-laravel-web
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini \
    && a2dissite 000-default \
    && a2enmod ssl rewrite headers reqtimeout \
    && a2enconf docker-php \
    && a2ensite chrono-laravel \
    && printf 'Listen 8443 https\n' > /etc/apache2/ports.conf \
    && printf 'ServerName localhost\nServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' > /etc/apache2/conf-available/chrono-laravel.conf \
    && a2enconf chrono-laravel \
    && find /opt/chrono -type d -exec chmod 0755 {} + \
    && find /opt/chrono -type f -exec chmod 0644 {} +
# Numeric runtime identity is overridden by Compose to match the existing
# private host directory. There is no root entrypoint or chmod/chown repair.
USER 65532:65532
ENTRYPOINT ["docker-php-entrypoint"]
# Running this image alone never starts a listener or provisions an instance.
CMD ["php", "artisan", "list", "--raw"]
