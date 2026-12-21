# Build context is the repository root (see .dockerignore).
FROM php:8.4.29-fpm-trixie@sha256:521d6cc399d3101d39f5043e3dd81a635ffd96b179e464a98bbc6b9fd55acc28 AS base
# opcache and sodium are already enabled in this image. The last line fails the build if anything is missing.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends postgresql-client-17 libpq5 libicu76 libfcgi-bin libpq-dev libicu-dev; \
    docker-php-ext-install -j"$(nproc)" pdo_pgsql bcmath intl pcntl; \
    apt-get purge -y --auto-remove libpq-dev libicu-dev; \
    rm -rf /var/lib/apt/lists/*; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    pg_dump --version | grep -q ' 17\.'; \
    command -v cgi-fcgi; \
    php -r 'foreach (["pdo_pgsql","bcmath","intl","pcntl","sodium","mbstring","curl","Zend OPcache"] as $e) if (! extension_loaded($e)) { fwrite(STDERR, "missing $e\n"); exit(1); }'

FROM base AS vendor
COPY --from=composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY backend/ ./
RUN set -eux; \
    mkdir -p bootstrap/cache storage/app/private storage/app/public storage/logs \
        storage/framework/cache/data storage/framework/sessions storage/framework/views; \
    composer dump-autoload --no-dev --classmap-authoritative --no-scripts --no-interaction; \
    php artisan package:discover --ansi

FROM base
COPY deploy/api/php.ini /usr/local/etc/php/conf.d/zz-rms.ini
COPY deploy/api/fpm.conf /usr/local/etc/php-fpm.d/zz-rms.conf
COPY --chmod=0755 deploy/api/entrypoint.sh /usr/local/bin/rms-entrypoint
COPY --chmod=0755 deploy/api/healthcheck.sh /usr/local/bin/rms-healthcheck
# Code belongs to root; the application can write only its cache and storage folders.
COPY --from=vendor /app /var/www/html
RUN chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["rms-entrypoint"]
CMD ["php-fpm"]
