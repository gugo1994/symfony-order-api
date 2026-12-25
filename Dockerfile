FROM composer:2 AS composer

FROM php:8.4-fpm-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip libicu-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY docker/php.ini /usr/local/etc/php/conf.d/orders.ini

WORKDIR /app
RUN mkdir var vendor && chown www-data:www-data var vendor
ENV COMPOSER_HOME=/tmp/composer
USER www-data
