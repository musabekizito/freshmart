# syntax=docker/dockerfile:1
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --prefer-dist --optimize-autoloader

FROM php:8.3-apache AS base
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev && docker-php-ext-install pdo_pgsql \
    && a2enmod rewrite && rm -rf /var/lib/apt/lists/* \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!' /etc/apache2/apache2.conf
WORKDIR /var/www/html

# Test image used by Jenkins (includes dev dependencies)
FROM base AS test
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . .
RUN apt-get update && apt-get install -y --no-install-recommends unzip git && composer install --no-interaction
CMD ["vendor/bin/phpunit"]

# Production image
FROM base AS production
COPY --from=vendor /app/vendor ./vendor
COPY src ./src
COPY public ./public
RUN chown -R www-data:www-data /var/www/html
HEALTHCHECK --interval=30s --timeout=3s CMD curl -fs http://localhost/health || exit 1
EXPOSE 80
