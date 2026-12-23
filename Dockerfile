# syntax=docker/dockerfile:1
# kurrentdb-demo-app runtime: FrankenPHP (PHP 8.5, worker mode).
# The base image lacks three things the demo needs (verified in the
# implementation plan, step 0): the PostgreSQL driver for Doctrine,
# pcntl (the projection consumer's SIGTERM handling), and Composer.
FROM dunglas/frankenphp:1.14.0-php8.5-trixie@sha256:b8e0919047838ea32771ef573d74df9a9128de1e908a999366e26c11bc6e7ba4

RUN install-php-extensions pdo_pgsql pcntl
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 /usr/bin/composer /usr/bin/composer
# This image loads its config from /etc/frankenphp/Caddyfile (the
# container log confirms it); the /etc/caddy/ path older docs mention is
# NOT read, and the image default there is an auto-HTTPS `localhost` site.
COPY Caddyfile /etc/frankenphp/Caddyfile
