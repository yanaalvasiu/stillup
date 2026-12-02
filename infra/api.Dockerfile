FROM composer:2 AS vendor
WORKDIR /app
COPY apps/api/composer.json apps/api/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

FROM php:8.4-fpm-alpine
RUN apk add --no-cache libpq-dev && docker-php-ext-install pdo_pgsql
WORKDIR /var/www/html
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY infra/fpm.conf /usr/local/etc/php-fpm.d/zz-pool.conf
COPY apps/api/ ./
COPY --from=vendor /app/vendor ./vendor
RUN composer dump-autoload --optimize --no-dev && chown -R www-data:www-data storage bootstrap/cache
USER www-data
