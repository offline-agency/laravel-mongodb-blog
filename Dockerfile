# One-command demo: docker compose up --build, then open http://localhost:8000
# (log in with test@test.com / demo). See "Run with Docker" in the README.

# 1. Front end: Vite builds Bootstrap 5.3 and Livewire's assets into public/build
FROM node:24.24.0-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
RUN npm run build

# 2. PHP 8.6.0 (the exact image tag, so a rebuild runs the PHP the benchmark reports name) with mbstring (Laravel, Termwind) and the MongoDB extension (installed with PIE, the PHP Foundation's extension installer)
FROM php:8.6.0-cli AS app
COPY --from=ghcr.io/php/pie:bin /pie /usr/local/bin/pie
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libssl-dev pkg-config libonig-dev \
    && pie install mongodb/mongodb-extension:2.5.10 \
    && docker-php-ext-install mbstring pdo_mysql \
    && apt-get purge -y --auto-remove libssl-dev pkg-config libonig-dev \
    && apt-get install -y --no-install-recommends libonig5 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY . .
COPY --from=assets /app/public/build ./public/build
RUN composer dump-autoload --no-dev --optimize \
    && cp .env.example .env \
    && chown -R www-data:www-data storage bootstrap/cache .env

USER www-data
EXPOSE 8000
ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
