# syntax=docker/dockerfile:1.7

# The production image of HomeChecker: FrankenPHP (PHP and Caddy in one process) serving public/, with the compiled frontend
# and the production composer dependencies baked in. One image, four roles chosen by CONTAINER_ROLE (see entrypoint.sh):
# web, queue, scheduler and migrate. Build from the repository root:
#   docker build -f docker/production/Dockerfile -t home-checker .

# ---------- base: the PHP runtime both stages share ----------
FROM dunglas/frankenphp:1-php8.5-alpine AS base

# redis is pinned: unpinned, the installer checks one version and PECL installs another (6.4.0), which fails the build
# (https://github.com/mlocati/docker-php-extension-installer/issues/1414). Raise it by hand.
RUN apk add --no-cache --upgrade \
        bash \
        curl \
        ca-certificates \
        tzdata \
        icu-libs \
        libzip \
        postgresql-libs \
    && install-php-extensions \
        bcmath \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        redis-6.3.0 \
        sockets \
        zip

# ---------- build: composer dependencies and the Vite build ----------
FROM base AS build

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    COMPOSER_MEMORY_LIMIT=-1

RUN apk add --no-cache git unzip nodejs-current npm

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

# The pnpm version package.json pins (its packageManager field).
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml .npmrc ./
RUN npm install -g "$(node -p "require('./package.json').packageManager")" \
    && pnpm install --frozen-lockfile

COPY . .

# The Vite build imports the Wayfinder route functions, which are generated from the routes and are not committed. Booting
# the app for that needs an APP_KEY but touches neither the database nor the key; the typefinder types are committed, so
# the Vite plugin's own generation (which needs a database) is switched off.
ENV SKIP_TYPE_GENERATION=1
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev --no-scripts \
    && APP_ENV=production APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= php artisan wayfinder:generate --with-form --no-interaction \
    && pnpm run build \
    && rm -rf node_modules resources/js/actions resources/js/routes resources/js/wayfinder

# ---------- runtime ----------
FROM base AS runtime

# Baked in by CI (the git tag or commit); "dev" for a local build. Shown in the container's labels and environment only.
ARG APP_VERSION=dev

ENV APP_ENV=production \
    APP_DEBUG=false \
    APP_VERSION=${APP_VERSION} \
    LOG_CHANNEL=stderr

RUN addgroup -g 1000 -S app \
    && adduser -u 1000 -S -G app -h /app app \
    && mkdir -p /app /data/caddy /config/caddy \
    && chown -R app:app /app /data/caddy /config/caddy

WORKDIR /app

COPY docker/production/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/production/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/production/entrypoint.sh /usr/local/bin/entrypoint
COPY docker/production/healthcheck.sh /usr/local/bin/healthcheck
RUN chmod +x /usr/local/bin/entrypoint /usr/local/bin/healthcheck

COPY --from=build --chown=app:app /app /app

# storage/app holds the invoice PDFs (the private disk): mount a volume there.
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/testing storage/framework/views \
        storage/app/private storage/logs bootstrap/cache \
    && chown -R app:app storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

USER app

EXPOSE 8080

STOPSIGNAL SIGTERM

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD ["/usr/local/bin/healthcheck"]

ENTRYPOINT ["/usr/local/bin/entrypoint"]
CMD []
