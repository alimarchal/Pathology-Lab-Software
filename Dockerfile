# syntax=docker/dockerfile:1
# One image, several roles (web, queue, scheduler, reverb, analyzer) selected by the command in docker-compose.yml.

FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --no-progress --optimize-autoloader --ignore-platform-reqs

FROM php:8.4-fpm-alpine AS app
RUN apk add --no-cache nginx supervisor postgresql-client libzip-dev icu-dev oniguruma-dev libpng-dev libjpeg-turbo-dev freetype-dev $PHPIZE_DEPS postgresql-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j2 pdo_pgsql pgsql zip intl mbstring gd bcmath pcntl opcache sockets \
 && apk del $PHPIZE_DEPS
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build
RUN mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache && chown -R www-data:www-data storage bootstrap/cache \
 && php artisan package:discover --ansi
COPY docker/nginx.conf /etc/nginx/http.d/default.conf
COPY docker/web-supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint
EXPOSE 80
ENTRYPOINT ["entrypoint"]
# default role: nginx + php-fpm
CMD ["supervisord", "-c", "/etc/supervisord.conf"]
