# PaxofiCloud PHP-FPM runtime image with the application baked in
# (deploy threat model P-1, P-2, P-9).
#
# Built by CI from a clean checkout after `composer install --no-dev`; nothing
# is fetched during the image build, so no credentials ever enter it.
#   docker build -f docker/production/php.Dockerfile -t paxoficloud-php:<sha> .
FROM php:8.4-fpm@sha256:5361cdab417e1b2b01e23634a5e093b12ad3a8c1fbcac4ee9e0e954fad2ba5d7

RUN set -eux; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql opcache bcmath; \
    rm -rf /tmp/* /usr/src/php.tar.xz

COPY docker/php/conf.d/paxoficloud.ini /usr/local/etc/php/conf.d/zz-paxoficloud.ini
COPY docker/production/php-production.ini /usr/local/etc/php/conf.d/zzz-paxoficloud-production.ini
COPY docker/php/php-fpm.conf /usr/local/etc/php-fpm.d/zz-paxoficloud.conf

WORKDIR /app
# Code is owned by root and only readable by www-data: a compromised PHP
# process cannot modify the application.
COPY --chown=root:root bin/ bin/
COPY --chown=root:root config/ config/
COPY --chown=root:root migrations/ migrations/
COPY --chown=root:root public/ public/
COPY --chown=root:root src/ src/
COPY --chown=root:root vendor/ vendor/
COPY --chown=root:root composer.json composer.lock ./
# The container sets travel with the release (deploy threat model P-14): the
# deploy agent copies the one for its host's environment out of this image
# and checks it. Staging keeps its original path so older agents still work.
COPY --chown=root:root deploy/staging/compose.yaml deploy/compose.yaml
COPY --chown=root:root deploy/production/compose.yaml deploy/production/compose.yaml
# Public certificate of the DNS API's authority, for the provider worker.
COPY --chown=root:root deploy/production/dns-api-ca.pem deploy/production/dns-api-ca.pem

ARG APP_REVISION=unknown
LABEL org.opencontainers.image.title="paxoficloud-php" \
      org.opencontainers.image.revision="${APP_REVISION}" \
      org.opencontainers.image.source="https://github.com/Paxofi-Technologies/paxofi-cloud"
ENV APP_REVISION=${APP_REVISION}

USER www-data
EXPOSE 9000
CMD ["php-fpm", "--nodaemonize"]
