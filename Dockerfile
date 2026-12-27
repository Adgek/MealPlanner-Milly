# syntax=docker/dockerfile:1
#
# Two images from one file, for both PHP services (`app` runs Apache, `scheduler`
# runs docker/scheduler.sh, `artisan schedule:run` once a minute):
#
#   dev    what compose.yaml builds (`target: dev`). The project is bind-mounted, and
#          Composer and Node live in the image, so the host needs no toolchain.
#   prod   the last stage, so the default: what the home server runs (MM-39,
#          deploy/docker-compose.yml). The code, its dependencies and the built assets
#          are baked in; nothing is installed at start.
#
# Both start from `base`, so PHP, its extensions and mysqldump are the same in each.

FROM php:8.4-apache-bookworm AS base

# Match the host user so files written into the bind mount (vendor/, public/build/,
# storage/) stay editable outside the container on Linux hosts. Docker Desktop on
# macOS virtualises ownership, so the default is fine there.
ARG APP_UID=1000
ARG APP_GID=1000

# --- System packages and PHP extensions -------------------------------------
# python3 is for the test suite only: it runs the recipe agent's own checker
# (tools/recipe-agent/scripts/check_recipe.py) against the app's validator, so
# the two can't drift (MM-32). The app itself never runs Python.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        git \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libwebp-dev \
        libzip-dev \
        python3 \
        tzdata \
        unzip; \
    docker-php-ext-configure intl; \
    # GD reads the recipe photos (JPEG, PNG, WebP, GIF) and writes the two sizes;
    # exif reads which way up a phone photo was taken (MM-35).
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        opcache \
        pdo_mysql \
        zip; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

# --- mysqldump, for the nightly backup (MM-10) --------------------------------
# Taken from the same mysql:8.4 image the `db` service runs, so the dump tool is
# always MySQL's own and the server's version. Debian's `default-mysql-client` is
# MariaDB's, whose dumps open with a line MySQL's own client refuses to restore,
# and MySQL's apt repository has no arm64 build. mysqldump needs only libraries
# Debian already has; the `mysql` shell is not copied, because restores run in the
# `db` container (README, "Backups").
COPY --from=mysql:8.4 /usr/bin/mysqldump /usr/local/bin/mysqldump
RUN mysqldump --version

# --- Apache -----------------------------------------------------------------
RUN set -eux; \
    a2enmod rewrite headers; \
    # Without this Apache logs a "could not reliably determine the server's fully
    # qualified domain name" warning on every start.
    echo 'ServerName localhost' > /etc/apache2/conf-available/servername.conf; \
    a2enconf servername
COPY docker/apache/app.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini

# --- Run as the host user ---------------------------------------------------
RUN set -eux; \
    groupmod -o -g "${APP_GID}" www-data; \
    usermod  -o -u "${APP_UID}" -g "${APP_GID}" www-data

WORKDIR /var/www/html

# === dev: the project bind-mounted, everything installed at start ============
FROM base AS dev

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    NPM_CONFIG_UPDATE_NOTIFIER=false \
    NPM_CONFIG_FUND=false

# --- Composer ---------------------------------------------------------------
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# --- Node + npm (for Vite) --------------------------------------------------
COPY --from=node:22-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
RUN set -eux; \
    ln -sf /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm; \
    ln -sf /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx; \
    node --version; \
    npm --version

COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/entrypoint"]
CMD ["apache2-foreground"]

# === prod, in three steps: PHP dependencies, assets, then the image ==========
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --optimize

# Debian, not Alpine: the lockfile's native build tools are glibc ones.
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# Tailwind reads Laravel's pagination views from vendor/ (resources/css/app.css).
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build

FROM base AS prod
# XDG_CONFIG_HOME: artisan tinker needs a folder www-data can write to.
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr XDG_CONFIG_HOME=/tmp
COPY docker/php/prod.ini /usr/local/etc/php/conf.d/zzz-prod.ini
# Port 8080, because www-data may not open a port below 1024.
RUN set -eux; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    sed -i 's/\*:80>/*:8080>/' /etc/apache2/sites-available/000-default.conf; \
    grep -q '\*:8080>' /etc/apache2/sites-available/000-default.conf; \
    echo 'Listen 8080' > /etc/apache2/ports.conf
COPY --from=vendor /var/www/html ./
COPY --from=assets /app/public/build ./public/build
# The code stays root-owned, read-only to the app; only these two are writable. The
# photos and the logs are on volumes, and a new volume starts as a copy of the folder
# here, owner included.
RUN mkdir -p storage/app/photos storage/logs && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 8080
# The config cache needs the server's environment, so it is built at start, not here.
# Migrations are not run here: scripts/deploy.sh runs them, after its backup.
CMD ["sh", "-c", "php artisan optimize && exec apache2-foreground"]
