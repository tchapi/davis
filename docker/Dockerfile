# syntax=docker/dockerfile:1

# Initial PHP image is available here:
# https://github.com/docker-library/php/blob/master/8.6/alpine3.25/fpm/Dockerfile
ARG fpm_user=82:82

# Base image, used to build extensions and the final image ———————————————————————
FROM php:8.6-fpm-alpine AS base-image

# Run update, and gets basic packages and packages for runtime
RUN apk --no-progress --update add --no-cache \
        curl unzip fcgi \
        # These are for php-intl
        icu-libs \
        # This one for LDAP
        libldap \
        # This one for IMAP
        libzip \
        # These are for GD (map image in mail)
        freetype \
        libjpeg-turbo \
        libpng \
        # This is for PostgreSQL
        libpq \
        # Timezone data, so that the TZ env var is honoured
        tzdata

# Build all extensions in a separate image ———————————————————————————————————————
FROM base-image AS extension-builder

# Install ALL build dependencies at once
# hadolint ignore=SC2086
RUN apk --update --virtual build-deps add --no-cache \
    # Intl support
    icu-dev \
    # PDO: PostgreSQL
    libpq-dev \
    # GD (map image in mail)
    freetype-dev libjpeg-turbo-dev libpng-dev \
    # LDAP auth support
    openldap-dev \
    # Zip lib for PHP-IMAP
    libzip-dev \
    $PHPIZE_DEPS

# Build ALL extensions in one RUN command to reduce layers
# and allow parallel compilation for extensions
RUN docker-php-ext-configure intl \
    && docker-php-ext-configure pdo_mysql --with-pdo-mysql=mysqlnd \
    && docker-php-ext-configure pgsql -with-pgsql=/usr/local/pgsql \
    && docker-php-ext-configure gd --with-freetype \
    && docker-php-ext-configure ldap \
    && docker-php-ext-configure zip \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        pdo_mysql \
        pgsql \
        pdo_pgsql \
        gd \
        ldap \
        zip \
    && docker-php-ext-enable gd \
    && apk del build-deps \
    && rm -rf /tmp/* /var/cache/apk/*

COPY ./docker/configurations/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

# Final image ————————————————————————————————————————————————————————————————————
FROM base-image

ARG fpm_user=82:82
ENV FPM_USER=${fpm_user}

# Production by default: the dev bundles are not installed in the image (composer --no-dev)
ENV APP_ENV=prod

ENV PHP_OPCACHE_MEMORY_CONSUMPTION="256" \
    PHP_OPCACHE_MAX_WASTED_PERCENTAGE="10"

LABEL org.opencontainers.image.authors="tchap@tchap.me"
LABEL org.opencontainers.image.url="https://github.com/tchapi/davis/pkgs/container/davis"
LABEL org.opencontainers.image.description="A simple, fully translatable admin interface for sabre/dav based on Symfony 7 and Bootstrap 5"

# Rapatriate built extensions
COPY --from=extension-builder /usr/local/etc/php/conf.d     /usr/local/etc/php/conf.d/
COPY --from=extension-builder /usr/local/lib/php/extensions /usr/local/lib/php/extensions/

# The base image ships without a php.ini, so PHP would run on its built-in (development-like) defaults:
# errors displayed to clients, and stack traces logged with their arguments, credentials included.
# Use the production configuration the base image provides, then our own overrides on top.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY ./docker/configurations/php-security.ini /usr/local/etc/php/conf.d/zz-security.ini

# This is for Hadolint
SHELL ["/bin/ash", "-eo", "pipefail", "-c"]

# PHP-FPM healthcheck
# In our own file, with its own [www] section: since 8.6 the base image's zz-docker.conf ends in [global]
RUN set -xe && printf '[www]\npm.status_path = /status\n' > /usr/local/etc/php-fpm.d/zz-status.conf
RUN curl https://raw.githubusercontent.com/renatomefi/php-fpm-healthcheck/v0.5.0/php-fpm-healthcheck \
    -o /usr/local/bin/php-fpm-healthcheck -s \
    && chmod +x /usr/local/bin/php-fpm-healthcheck

# Davis installation
COPY --chown=${FPM_USER} . /var/www/davis
WORKDIR /var/www/davis

# Install Composer 2, then dependencies, compress the rather big INTL package, and then cleanup (only useful when using --squash)
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
RUN APP_ENV=prod COMPOSER_ALLOW_SUPERUSER=1 composer install --no-ansi --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader \
    && php ./vendor/symfony/intl/Resources/bin/compress \
    && rm -rf /var/www/davis/docker

# composer install (and its cache warmup) ran as root: give the runtime directories back to the FPM user,
# otherwise PHP-FPM can neither write its cache nor its logs (500 on every request, and no log to tell)
RUN mkdir -p var/log var/cache && chown -R ${FPM_USER} var

# Where the SQLite database lives in our compose file: a new named volume mounted there takes
# this ownership (an existing volume or a bind mount keeps its own).
# 1777 because a tmpfs mounted there takes the mode but is owned by root (it's what Docker
# gives a tmpfs on a path that doesn't exist, which was the case before)
RUN mkdir -p /data && chown ${FPM_USER} /data && chmod 1777 /data

USER $FPM_USER

HEALTHCHECK --interval=30s --timeout=1s CMD ["php-fpm-healthcheck"]
