# syntax=docker/dockerfile:1.7

ARG PHP_VERSION=8.5

FROM php:${PHP_VERSION}-fpm-bookworm AS php-base

FROM php-base AS php-extensions

RUN apt-get update && apt-get install -y --no-install-recommends \
    libfreetype6-dev \
    libicu-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libwebp-dev \
    libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        pcntl \
        pdo_mysql \
        zip \
    && rm -rf /var/lib/apt/lists/*

FROM php-extensions AS vendor
WORKDIR /app

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --no-autoloader \
    --no-scripts

FROM vendor AS application

ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr

COPY app ./app
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
COPY lang ./lang
COPY public ./public
COPY resources ./resources
COPY routes ./routes
COPY artisan ./artisan

RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover --ansi \
    && php artisan filament:assets --ansi

FROM node:24-alpine AS assets
WORKDIR /app

COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci --include=dev

COPY --from=application /app/vendor ./vendor
COPY app ./app
COPY resources ./resources
COPY public ./public
COPY vite.config.js ./
RUN npm run build

FROM php-base AS runtime

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PORT=8080 \
    ENABLE_QUEUE_WORKER=true

RUN apt-get update && apt-get install -y --no-install-recommends \
    gettext-base \
    gosu \
    libfreetype6 \
    libicu72 \
    libjpeg62-turbo \
    libpng16-16 \
    libwebp7 \
    libzip4 \
    nginx \
    supervisor \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* /usr/src/php.tar.xz /usr/local/include/php /usr/local/lib/php/build \
    && rm -f /usr/local/bin/phpize /usr/local/bin/php-config /usr/local/bin/pear /usr/local/bin/pecl \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -f /etc/nginx/sites-enabled/default /etc/nginx/sites-available/default /usr/local/etc/php-fpm.d/www.conf

COPY --from=php-extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=php-extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

WORKDIR /var/www/html

COPY --from=application /app ./
COPY --from=assets /app/public/build ./public/build

COPY docker/php.ini /usr/local/etc/php/conf.d/99-app.ini
COPY docker/php-fpm-www.conf /usr/local/etc/php-fpm.d/zz-www.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf.template
COPY docker/supervisord.conf /etc/supervisor/supervisord.conf
COPY docker/supervisor /etc/supervisor/conf.d
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/entrypoint

RUN --mount=type=bind,from=vendor,source=/usr/bin/composer,target=/usr/bin/composer \
    composer check-platform-reqs --no-dev \
    && mkdir -p storage/app/public /run/nginx /run/supervisor \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
  CMD curl -fsS "http://127.0.0.1:${PORT}/up" || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/supervisord.conf"]
