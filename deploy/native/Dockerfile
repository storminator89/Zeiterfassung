# syntax=docker/dockerfile:1
FROM php:8.6.1-apache-trixie@sha256:e3165d36189834070b41574d388dbd831cc5ecfefe0e925e2bcc49dfdf42fca5
RUN --mount=type=bind,source=deploy/php/install-mbstring.sh,target=/install-mbstring.sh sh /install-mbstring.sh
WORKDIR /var/www/html
COPY --exclude=deploy . /var/www/html
RUN find /var/www/html -type d -exec chmod 755 {} + \
    && find /var/www/html -type f -exec chmod 644 {} + \
    && mkdir -p /var/lib/chrono && chown www-data:www-data /var/lib/chrono \
    && chmod 700 /var/lib/chrono \
    && printf '<Directory /var/www/html>\nAllowOverride All\nOptions -Indexes\n</Directory>\n' > /etc/apache2/conf-available/chrono.conf \
    && a2enconf chrono
ENV APP_DATA_DIR=/var/lib/chrono
VOLUME /var/lib/chrono
EXPOSE 80
