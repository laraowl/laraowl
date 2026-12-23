# syntax=docker/dockerfile:1
FROM composer:2 AS composer
FROM node:22-bookworm-slim AS node

FROM dunglas/frankenphp:1-php8.4-bookworm AS php
# Avoid the phpser header dependency in the default Redis 6.4 build.
RUN install-php-extensions pdo_mysql pdo_pgsql gd bcmath zip exif pcntl redis-6.3.0 opcache intl

FROM php AS build
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
WORKDIR /usr/share/caddy/html
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/views storage/framework/sessions storage/logs storage/app/public storage/app/private \
 && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --optimize-autoloader \
 && php artisan package:discover
ARG VITE_APP_NAME
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT
ARG VITE_REVERB_SCHEME
RUN npm ci --ignore-scripts --no-audit --no-fund && npm run build && rm -rf node_modules

FROM caddy:2-alpine AS edge
COPY docker/Caddyfile /etc/caddy/Caddyfile

FROM php AS classic
WORKDIR /usr/share/caddy/html
COPY --from=build --chown=www-data:www-data /usr/share/caddy/html .
ENV XDG_CONFIG_HOME=/tmp/config XDG_DATA_HOME=/tmp/data
RUN chown www-data:www-data storage bootstrap/cache
ENV HOME=/tmp
USER www-data
ENTRYPOINT ["sh", "docker/entrypoint.sh"]
CMD ["frankenphp", "run", "--adapter", "caddyfile", "--config", "docker/Classic.Caddyfile"]
