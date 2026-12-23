# Base images are written out in full (no variables) so Dependabot can read and update them. When Docker Hub
# cannot be reached, the image workflow takes the same images from Google's mirror of Docker Hub instead.

# ---------------------------------------------------------------------------
# Stage 1: install PHP dependencies from composer.lock
# ---------------------------------------------------------------------------
FROM composer:2.11 AS vendor

WORKDIR /build/api
COPY api/composer.json api/composer.lock ./
# Platform requirements are checked against the runtime image below, not this one
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --optimize-autoloader \
        --ignore-platform-reqs

# ---------------------------------------------------------------------------
# Stage 2: frontend libraries (package-lock.json) and minified Londerland CSS/JS
# ---------------------------------------------------------------------------
FROM node:26-alpine AS frontend

WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY scripts/build-frontend.mjs scripts/
COPY css css
COPY js js
# the build adds a version to the font addresses in the stylesheets, so it needs the font files they link to
COPY less/icons/themify-icons/fonts less/icons/themify-icons/fonts
RUN npm run build

# ---------------------------------------------------------------------------
# Stage 3: runtime image (Apache + PHP), everything baked in
# ---------------------------------------------------------------------------
# Pinned to an exact PHP release so a security fix ships as soon as its image exists;
# Dependabot opens a pull request for each new PHP release.
FROM php:8.6.1-apache

ARG LONDERLAND_COMMIT=unknown

# Port Apache listens on inside the container. 80 works for any user on Docker 20.10+;
# set another (for example 8080) only if an unprivileged --user may not bind port 80 on your system.
ENV LONDERLAND_PORT=80
# Time zone for PHP and logs; override with -e TZ=Europe/Amsterdam
ENV TZ=UTC

# Day of the build (set by the image workflow). Changing it makes the step below run again instead of coming
# from the build cache, so every daily or weekly rebuild picks up that day's Debian security updates.
ARG APT_UPGRADE_DATE=unset

# Debian security updates for the packages in the base image (Apache, OpenSSL, ...). The official PHP image is
# only rebuilt now and then, and Dependabot only watches its tag (php:8.6.1-apache), not the Debian packages
# inside it, so a fixed Apache would otherwise not reach this image until the next PHP release.
# Then the PHP extensions that are not in the base image (zip, ldap, mysqli, mbstring).
# The official image stopped building mbstring in itself from PHP 8.6; it needs libonig-dev to compile.
# Build-only packages are removed afterwards.
RUN set -eux; \
    echo "Debian updates as of ${APT_UPGRADE_DATE}"; \
    apt-get update; \
    DEBIAN_FRONTEND=noninteractive apt-get upgrade -y --no-install-recommends; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get install -y --no-install-recommends libzip-dev libldap2-dev libonig-dev; \
    docker-php-ext-configure ldap --with-libdir="lib/$(dpkg-architecture --query DEB_BUILD_MULTIARCH)"; \
    docker-php-ext-install -j"$(nproc)" zip ldap mysqli mbstring; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark; \
    find /usr/local -type f -executable -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search | awk 'sub(":$", "", $1) { print $1 }' | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    php -m | grep -qi '^zip$'; php -m | grep -qi '^ldap$'; php -m | grep -qi '^pdo_sqlite$'; php -m | grep -qi '^mbstring$'

# Apache listens on ${LONDERLAND_PORT}; its run, lock and log folders are already writable for any user
RUN set -eux; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    a2enmod rewrite headers; \
    sed -i 's/^Listen 80$/Listen ${LONDERLAND_PORT}/' /etc/apache2/ports.conf; \
    sed -i 's/<VirtualHost \*:80>/<VirtualHost *:${LONDERLAND_PORT}>/' /etc/apache2/sites-available/000-default.conf; \
    grep -q 'Listen ${LONDERLAND_PORT}' /etc/apache2/ports.conf

COPY --chmod=644 docker/php.ini "$PHP_INI_DIR/conf.d/zz-londerland.ini"
COPY --chmod=644 docker/apache-londerland.conf /etc/apache2/conf-enabled/londerland.conf
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/londerland-entrypoint

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /build/api/vendor ./api/vendor
COPY --from=frontend --chown=www-data:www-data /build/assets/vendor ./assets/vendor
COPY --from=frontend --chown=www-data:www-data /build/css/*.min.css ./css/
COPY --from=frontend --chown=www-data:www-data /build/js/*.min.js ./js/

# Docker.txt marks this as a Docker install (shown under Settings > About);
# Github.txt holds the commit used for cache-busting static files.
# The program files only need to be readable; only the data folder is written to.
RUN set -eux; \
    rm -rf docker Dockerfile .dockerignore package.json package-lock.json scripts/build-frontend.mjs; \
    touch Docker.txt; \
    printf '%s' "$LONDERLAND_COMMIT" > Github.txt; \
    mkdir -p data; \
    chown -R www-data:www-data /var/www/html; \
    chmod -R a+rX /var/www/html

VOLUME ["/var/www/html/data"]
EXPOSE 80

ENTRYPOINT ["londerland-entrypoint"]
CMD ["apache2-foreground"]
