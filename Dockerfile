# syntax=docker/dockerfile:1
#
# Two images, one build context.
#
#   php    — PHP-FPM running the application (default target). The same image runs the
#            scheduler service: `gcgov-scheduler` instead of php-fpm.
#   nginx  — nginx serving the application's static assets and proxying to php
#   dev    — php plus dev dependencies, for the local compose stack
#
# nginx needs the application's www/ directory to serve theme assets, so it is built
# from the same context and tagged in lockstep with php. Two images that can never
# disagree about which release they are serving.
#
# Build both:
#   docker build --target php   -t ghcr.io/gcgov/<app>/php   --build-arg APP_VERSION=$(git rev-parse HEAD) .
#   docker build --target nginx -t ghcr.io/gcgov/<app>/nginx .

# ---- base: PHP-FPM + the extensions the framework requires ----
#
# Pinned to bookworm rather than floating on php:8.4-fpm: the chrome stage below
# installs chrome-headless-shell's shared libraries by name, and those names differ
# between Debian releases (libasound2 became libasound2t64 in trixie). A base image
# that changes Debian release under us would break the PDF renderer at build time.
FROM php:8.4-fpm-bookworm AS base

# Extra trusted CA certificates, for a network whose proxy inspects HTTPS. Such a proxy
# re-signs every site with its own root certificate. The host trusts that root; a build
# container does not, so pecl, composer and `gf chrome:install` fail. pecl hides the
# cause behind "No releases available for package"; composer and Guzzle report
# "self-signed certificate in certificate chain". Put the proxy's root certificate in
# docker/certs/ (PEM or DER, .crt/.cer/.pem, one certificate per file) and every later
# download in every stage trusts it. Certificate checks stay on.
#
# The directory's contents are gitignored, so CI and release builds see it empty and this
# step changes nothing there. It runs before the downloads below, so adding a certificate
# re-runs them.
COPY docker/certs/ /tmp/extra-ca/
RUN set -eux; \
    mkdir -p /usr/local/share/ca-certificates/extra; \
    for f in /tmp/extra-ca/*.crt /tmp/extra-ca/*.cer /tmp/extra-ca/*.pem; do \
        [ -e "$f" ] || continue; \
        name="$(basename "$f")"; \
        #normalise to the PEM .crt that update-ca-certificates reads - fails on a non-certificate \
        openssl x509 -in "$f" -out "/usr/local/share/ca-certificates/extra/${name%.*}.crt"; \
    done; \
    rm -rf /tmp/extra-ca; \
    update-ca-certificates

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        git unzip libsodium-dev libzip-dev; \
    #sockets: the framework requires chrome-php/chrome, whose chrome-php/wrench needs it, \
    #and composer install refuses the lock without it \
    docker-php-ext-install -j"$(nproc)" sodium zip opcache sockets; \
    #install the mongo extension \
    #libssl-dev must be present first: pecl builds libmongoc without TLS or crypto when \
    #the OpenSSL headers are missing, and that build cannot authenticate with SCRAM-SHA-256 \
    #or open a TLS connection - every query fails, and /health/ready answers 503 \
    apt-get install -y --no-install-recommends libssl-dev; \
    pecl install mongodb; \
    docker-php-ext-enable mongodb; \
    #fail the build, not the deploy, if the extension still came out without TLS or crypto \
    php -r 'ob_start(); phpinfo(INFO_MODULES); $i = ob_get_clean(); exit(preg_match("/libmongoc SSL => enabled/", $i) && preg_match("/libmongoc crypto => enabled/", $i) ? 0 : 1);'; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

# The base image ships no php.ini and a pool config that assumes a root master.
# Replace both — see docker/php/php-fpm.d/zz-app.conf for why www.conf goes.
COPY docker/php/conf.d/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/php-fpm.d/zz-app.conf /usr/local/etc/php-fpm.d/zz-app.conf
RUN rm -f /usr/local/etc/php-fpm.d/www.conf /usr/local/etc/php-fpm.d/www.conf.default

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/app

# ---- vendor: production dependencies, resolved from the committed lock ----
FROM base AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-progress

# ---- chrome: the headless browser the framework renders PDFs through ----
#
# `gf chrome:install` downloads the Chrome for Testing Stable build into
# srv/chrome/{version}/ and records it in srv/chrome/installation.json, which is what
# \gcgov\framework\services\chrome\chrome reads at runtime. Done in a stage of its own
# so the ~150 MB download happens once for a two-target build, and so the shared
# libraries it needs are not carried by the vendor layer.
#
# The command only locates the application root (vendor/autoload.php + app/app.php);
# it reads no configuration, so no environment variables are needed to build.
FROM base AS chrome
COPY --from=vendor /var/www/app/vendor ./vendor
COPY composer.json ./
COPY app/app.php ./app/app.php
RUN vendor/bin/gf chrome:install

# ---- supercronic: the cron runner of the scheduler service ----
#
# gcgov/deploy runs an application's Scheduled Tasks in a scheduler service: a second
# container from the php image, started with `gcgov-scheduler` (docker/scheduler/) instead
# of php-fpm. That script turns the SCHEDULE variable into a crontab and hands it to
# supercronic, a cron built for containers: it runs as the image's own user, logs every
# run to the container's output, passes the environment through to each task, never
# starts a task while the previous run of it is still going, and waits for running tasks
# on SIGTERM.
#
# Built from source rather than downloaded. `go install` checks the module against the Go
# checksum database, so the version pin below is also an integrity pin, with no checksum
# to copy by hand. timetzdata embeds the time zone database, so the scheduler does not
# depend on the zoneinfo files of the php base image.
#
# Dependabot moves the golang image. It does not move SUPERCRONIC_VERSION: bump that by
# hand from https://github.com/aptible/supercronic/releases.
FROM golang:1.27.4-bookworm AS supercronic
ARG SUPERCRONIC_VERSION=v0.2.51
# The proxy root certificates from docker/certs/, which the base stage added to its trust
# store. Without them `go install` fails behind an inspecting proxy, as composer does.
COPY --from=base /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/ca-certificates.crt
RUN CGO_ENABLED=0 GOBIN=/out go install -trimpath -tags timetzdata -ldflags='-s -w' \
        "github.com/aptible/supercronic@${SUPERCRONIC_VERSION}"

# ---- dev: full dependencies for the local compose stack ----
FROM base AS dev
COPY docker/php/conf.d/dev.ini /usr/local/etc/php/conf.d/zzz-dev.ini
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates fonts-liberation fonts-dejavu-core \
        libasound2 libatk-bridge2.0-0 libatk1.0-0 libcairo2 libcups2 libdbus-1-3 \
        libexpat1 libfontconfig1 libgbm1 libglib2.0-0 libnspr4 libnss3 \
        libpango-1.0-0 libx11-6 libxcb1 libxcomposite1 libxdamage1 libxext6 \
        libxfixes3 libxkbcommon0 libxrandr2; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN composer install --no-scripts --no-interaction --prefer-dist --no-progress
COPY . /var/www/app
COPY --from=chrome /var/www/app/srv/chrome ./srv/chrome
COPY --from=supercronic /out/supercronic /usr/local/bin/supercronic
COPY --chmod=0755 docker/scheduler/gcgov-scheduler /usr/local/bin/gcgov-scheduler
RUN set -eux; \
    mkdir -p srv/tmp/tmp srv/tmp/sessions srv/tmp/files srv/tmp/opcache srv/tmp/soaptmp srv/profile logs; \
    chown -R www-data:www-data /var/www/app
USER www-data
CMD ["php-fpm"]

# ---- php: the production application image ----
FROM base AS php

# The deployed release, surfaced by GET {basePath}/health so a deploy can be verified
# rather than assumed. Passed by the release workflow; "unknown" locally.
ARG APP_VERSION=unknown
ENV APP_VERSION=${APP_VERSION}

# chrome-headless-shell's shared libraries. Without these the binary copied in below
# exits immediately and every PDF route answers 500 — a failure that only shows up the
# first time someone prints a document, so the libraries belong in the image, not in a
# runbook. The list is the chrome-headless-shell set: no GTK, no X client libraries
# beyond what the compositor needs.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates fonts-liberation fonts-dejavu-core \
        libasound2 libatk-bridge2.0-0 libatk1.0-0 libcairo2 libcups2 libdbus-1-3 \
        libexpat1 libfontconfig1 libgbm1 libglib2.0-0 libnspr4 libnss3 \
        libpango-1.0-0 libx11-6 libxcb1 libxcomposite1 libxdamage1 libxext6 \
        libxfixes3 libxkbcommon0 libxrandr2; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

COPY --from=vendor /var/www/app/vendor ./vendor
COPY . /var/www/app
COPY --from=chrome /var/www/app/srv/chrome ./srv/chrome
# The scheduler service's runner and entrypoint. php-fpm never calls either; see the
# supercronic stage.
COPY --from=supercronic /out/supercronic /usr/local/bin/supercronic
COPY --chmod=0755 docker/scheduler/gcgov-scheduler /usr/local/bin/gcgov-scheduler
RUN set -eux; \
    mkdir -p srv/tmp/tmp srv/tmp/sessions srv/tmp/files srv/tmp/opcache srv/tmp/soaptmp srv/profile logs; \
    chown -R www-data:www-data /var/www/app

# Nothing in the image needs to be writable by the application except srv/tmp and logs.
# PHP errors and every framework record go to stderr. logs/ stays writable for an
# application that sets logging.destination to "file". Production mounts nothing there,
# so a deploy discards whatever lands in it.
# The JWT signing keys and every other secret are provisioned at runtime, never baked
# in — they are gitignored, so they are not in this build context at all.
USER www-data
EXPOSE 9000
CMD ["php-fpm"]

# ---- nginx: serves static assets, proxies everything else to php ----
FROM nginx:1.31-alpine AS nginx
COPY docker/nginx/default.conf.template /etc/nginx/templates/default.conf.template
# Only the web root: nginx has no business being able to read the application's PHP.
COPY www /var/www/app/www

# The framework serves health at {basePath}/health, so the URL depends on the
# application's base path — set HEALTH_URL to match when it is not the domain root.
ENV HEALTH_URL="http://localhost/health"

# Exercises the whole path — nginx, FPM, PHP, and the framework's route table — rather
# than asking whether a process is running. Liveness only: /health does no I/O, so a
# database blip cannot put the container into a restart loop. Readiness
# ({basePath}/health/ready, which pings Mongo) is what the deploy gate gets to decide on.
HEALTHCHECK --interval=15s --timeout=3s --start-period=20s --retries=3 \
    CMD wget --quiet --tries=1 --spider "$HEALTH_URL" || exit 1
