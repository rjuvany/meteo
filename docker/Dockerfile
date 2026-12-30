# syntax=docker/dockerfile:1
# Estació Meteo — multi-stage image.
#   target "app": PHP-FPM application (also used for the scheduler)
#   target "web": Nginx serving public/ and proxying PHP to "app"

ARG PHP_VERSION=8.5

# ---------- Composer dependencies (no dev packages) ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --ignore-platform-req=ext-pdo_pgsql
COPY src/ src/
RUN composer dump-autoload --no-dev --classmap-authoritative

# ---------- PHP-FPM runtime ----------
FROM php:${PHP_VERSION}-fpm-alpine AS app
RUN apk add --no-cache icu-libs libpq tzdata \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev postgresql-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl \
 && (php -m | grep -qi opcache || docker-php-ext-install opcache) \
 && apk del .build-deps \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php/php.ini "$PHP_INI_DIR/conf.d/zz-meteo.ini"
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/zz-meteo.conf
COPY docker/php/entrypoint.sh /usr/local/bin/meteo-entrypoint
COPY docker/php/scheduler.sh /usr/local/bin/meteo-scheduler

WORKDIR /var/www/meteo
COPY --from=vendor /app/vendor vendor/
COPY bin/ bin/
COPY database/ database/
COPY public/ public/
COPY resources/ resources/
COPY src/ src/
COPY templates/ templates/
COPY composer.json ./
COPY docs/openapi.yaml docs/openapi.yaml

# Freeze the asset version so it does not depend on file mtimes.
RUN find public/assets -type f -exec sha256sum {} + | sort | sha256sum | cut -c1-10 > public/assets/version.txt \
 && mkdir -p storage/cache storage/logs \
 && chown -R www-data:www-data storage \
 && chmod +x bin/console /usr/local/bin/meteo-entrypoint /usr/local/bin/meteo-scheduler

USER www-data
ENTRYPOINT ["meteo-entrypoint"]
CMD ["php-fpm"]

# ---------- Nginx front ----------
FROM nginx:1.27-alpine AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/meteo/public /var/www/meteo/public
