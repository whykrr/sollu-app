# ==========================================
# Base Stage: PHP 8.3 FPM + Extensions
# ==========================================
FROM php:8.3-fpm-alpine AS php-base

# Patch OS level libraries (CVE/keamanan)
RUN apk update && apk upgrade --no-cache

# Install PHP extensions menggunakan extension-installer resmi
COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

RUN install-php-extensions \
    pdo_mysql \
    pdo_pgsql \
    zip \
    gd \
    intl \
    opcache \
    bcmath \
    pcntl \
    exif

# ==========================================
# Stage 1: Build PHP Vendor Dependencies
# ==========================================
FROM php-base AS php-build

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Salin manifest terlebih dahulu agar layer composer ter-cache selama lockfile tidak berubah
COPY composer.json composer.lock ./

# Unduh dependensi tanpa script & autoloader (BuildKit cache mount untuk mempercepat unduhan)
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# Salin source code aplikasi
COPY . .

# Pastikan direktori cache & storage tersedia sebelum package:discover berjalan
RUN mkdir -p bootstrap/cache \
             storage/framework/cache \
             storage/framework/sessions \
             storage/framework/views \
             storage/logs

# Generate optimized classmap autoloading & package discovery
RUN composer dump-autoload --no-dev --optimize --no-interaction --no-scripts \
    && php artisan package:discover --ansi


# ==========================================
# Stage 2: Build Node.js Assets (Vite)
# ==========================================
FROM node:20-alpine AS node-build

WORKDIR /app

# Salin package manifest terlebih dahulu untuk npm caching
COPY package*.json ./
RUN --mount=type=cache,target=/root/.npm \
    npm ci || npm install

COPY . .

# Ambil vendor (termasuk Ziggy) dari stage php-build
COPY --from=php-build /var/www/html/vendor ./vendor

# Build-time Vite env vars untuk Laravel Reverb (WebSocket)
ARG VITE_APP_NAME="Sollu Indonesia"
ARG VITE_REVERB_APP_KEY=""
ARG VITE_REVERB_HOST=""
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME="https"

ENV VITE_APP_NAME=$VITE_APP_NAME \
    VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY \
    VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT \
    VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME

RUN npm run build


# ==========================================
# Stage 3: Final Production Runtime Image
# ==========================================
FROM php-base

# Install runtime server (Nginx, Supervisor, Curl)
RUN apk add --no-cache \
        nginx \
        supervisor \
        curl

WORKDIR /var/www/html

# Copy source code & dependencies bersih dari build stage
COPY --from=php-build --chown=www-data:www-data /var/www/html /var/www/html
COPY --from=node-build --chown=www-data:www-data /app/public/build /var/www/html/public/build

# Copy custom config (Nginx, Supervisor, PHP, PHP-FPM Pool)
COPY ./docker/nginx.conf /etc/nginx/http.d/default.conf
COPY ./docker/supervisord.conf /etc/supervisord.conf
COPY ./docker/php-production.ini /usr/local/etc/php/conf.d/app.ini
COPY ./docker/php-fpm-www.conf /usr/local/etc/php-fpm.d/zz-sollu-www.conf

# Pastikan direktori storage & bootstrap cache ada dan permission sesuai
RUN mkdir -p /var/www/html/storage/framework/cache \
             /var/www/html/storage/framework/sessions \
             /var/www/html/storage/framework/views \
             /var/www/html/storage/logs \
             /var/www/html/storage/logs/query \
             /var/www/html/storage/app/private/exports \
             /var/www/html/storage/app/private/imports \
             /var/www/html/bootstrap/cache \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Linked storage untuk public access
RUN ln -s /var/www/html/storage/app/public /var/www/html/public/storage

# Setup crontab untuk menjalankan Laravel schedule:run via Linux crond setiap menit
RUN echo "* * * * * su -s /bin/sh www-data -c 'HOME=/var/www/html php /var/www/html/artisan schedule:run --no-interaction' >> /var/www/html/storage/logs/schedule.log 2>&1" > /etc/crontabs/root \
    && chmod 0600 /etc/crontabs/root

EXPOSE 80 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD curl -f http://127.0.0.1/up || exit 1

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf"]
