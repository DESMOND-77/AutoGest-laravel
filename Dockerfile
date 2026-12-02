# syntax=docker/dockerfile:1

# ---- 1. Assets (Vite + Tailwind) ----
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
RUN npm run build

# ---- 2. Dépendances PHP ----
FROM composer:2 AS vendor
# WITH_DEV=true embarque faker/factories (nécessaire pour SEED_DEMO=true).
ARG WITH_DEV=false
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install $([ "$WITH_DEV" = "true" ] || echo --no-dev) --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs

# ---- 3. Image d'exécution : nginx + php-fpm + supervisor ----
FROM php:8.4-fpm AS app
ARG WITH_DEV=false

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/download/2.7.20/install-php-extensions /usr/local/bin/
RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx supervisor gettext-base \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default \
    && install-php-extensions pdo_pgsql pgsql bcmath gd intl zip opcache

WORKDIR /var/www/html

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload $([ "$WITH_DEV" = "true" ] || echo --no-dev) --optimize --no-interaction \
    && mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENV PORT=10000
EXPOSE 10000
ENTRYPOINT ["entrypoint.sh"]
