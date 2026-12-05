# EventOS backend – PHP 8.4 FPM image (one image, several roles: api, worker, scheduler).
# Build from the repository root:  docker build -f infra/docker/backend.Dockerfile -t eventos-backend .

FROM composer:2 AS vendor
WORKDIR /app
COPY apps/backend/composer.json apps/backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY apps/backend/ ./
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

FROM php:8.4-fpm-alpine AS runtime

RUN apk add --no-cache icu-libs libzip \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql intl bcmath opcache zip pcntl \
 && pecl install redis && docker-php-ext-enable redis \
 && apk del .build-deps

COPY infra/docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY infra/docker/php/security.ini /usr/local/etc/php/conf.d/security.ini

WORKDIR /var/www/backend
COPY --from=vendor --chown=www-data:www-data /app ./

RUN rm -rf tests .env* \
 && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs storage/app/public storage/app/private bootstrap/cache \
 && chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 9000
CMD ["php-fpm"]
