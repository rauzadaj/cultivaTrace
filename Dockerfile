FROM php:8.4-fpm@sha256:89598ce2b089ebe8dd3772f7188a2d47300145fbcea6578de2db96c8e8f026bb AS php_base

# Symfony 8.1 requires PHP >= 8.4.1; keep current 8.4 security patches.
RUN php -r 'if (PHP_VERSION_ID < 80401) { exit(1); }'

RUN apt-get update && apt-get install -y \
    nginx \
    gettext-base \
    unzip \
    curl \
    openssl \
    libicu-dev \
    libpq-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    libsodium-dev \
    && docker-php-ext-install intl pdo pdo_pgsql zip mbstring xml opcache sodium \
    && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/nginx/sites-enabled/default /etc/nginx/conf.d/default.conf

COPY --from=composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 /usr/bin/composer /usr/bin/composer

FROM php_base AS composer_deps

WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
ARG INSTALL_DEV_DEPENDENCIES=0
RUN if [ "$INSTALL_DEV_DEPENDENCIES" = "1" ]; then \
      composer install --no-interaction --prefer-dist --optimize-autoloader --no-scripts; \
    else \
      composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts; \
    fi

FROM node:20-alpine@sha256:fb4cd12c85ee03686f6af5362a0b0d56d50c58a04632e6c0fb8363f609372293 AS frontend_build

WORKDIR /app/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci
COPY frontend/ ./
RUN npm run build

FROM php_base AS prod

WORKDIR /var/www/html

COPY . .
COPY --from=composer_deps /app/vendor ./vendor
COPY --from=frontend_build /app/frontend/dist/ ./public/
COPY docker/nginx/railway.conf.template /etc/nginx/templates/default.conf.template
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && mkdir -p var/cache var/log public

EXPOSE 80

ENTRYPOINT ["docker-entrypoint.sh"]
CMD []
