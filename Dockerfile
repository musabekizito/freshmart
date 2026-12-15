# syntax=docker/dockerfile:1

# ---- Composer dependencies (runtime only) ----
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --prefer-dist --optimize-autoloader

# ---- Base: PHP + Apache + PostgreSQL driver ----
FROM php:8.3-apache AS base
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev curl \
    && docker-php-ext-install pdo_pgsql \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/* \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!' /etc/apache2/apache2.conf
WORKDIR /var/www/html

# ---- Test image used by Jenkins (includes dev dependencies) ----
FROM base AS test
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip git \
    && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock* ./
RUN composer install --no-interaction --no-scripts
COPY . .
RUN composer dump-autoload && mkdir -p build
CMD ["vendor/bin/phpunit", "--testsuite", "unit"]

# ---- Production image ----
FROM base AS production
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/hardening.conf \
    && a2enconf hardening
COPY --from=vendor /app/vendor ./vendor
COPY src ./src
COPY bin ./bin
COPY public ./public
RUN chown -R www-data:www-data /var/www/html
HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
  CMD curl -fs http://localhost/health || exit 1
EXPOSE 80