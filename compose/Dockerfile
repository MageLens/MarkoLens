# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

ARG PHP_IMAGE=php:8.6-cli-bookworm@sha256:2f60422782f43c2c09507de56c8e9085aebcde8c8316b32332520383802115c4
FROM composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS tools
WORKDIR /tools
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-dev --no-plugins --no-scripts --no-interaction --no-progress

FROM node:24.22.3-bookworm-slim@sha256:873f586f3794f52281bd039bf02c048a0be08fde619338f9941bad1eb6b34530 AS core
WORKDIR /tools
COPY report/package*.json ./
RUN npm ci --omit=dev --omit=optional --ignore-scripts --no-audit --no-fund

FROM tools AS report
WORKDIR /opt/report
COPY --from=core /tools/node_modules/@magelens/core/php-coverage/v1/composer.* ./
RUN composer install --ignore-platform-req=ext-pcov --prefer-dist --no-dev --no-plugins --no-scripts --no-interaction --no-progress

FROM node:24.22.3-bookworm-slim@sha256:873f586f3794f52281bd039bf02c048a0be08fde619338f9941bad1eb6b34530 AS javascript
WORKDIR /tools
COPY javascript/package*.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund

FROM ${PHP_IMAGE} AS pcov
COPY --from=core /tools/node_modules/@magelens/core/php-coverage/v1/ /opt/php-coverage/
RUN sh /opt/php-coverage/build-pcov.sh /opt/pcov

# Compile the template hooks against the runtime ABI.
FROM ${PHP_IMAGE} AS hooks
WORKDIR /tmp/hooks
ADD --checksum=sha256:796676e071b2c6502c4dbdacccd1a2b29e12bf81d5d514b7ba85ce37de232073 https://pecl.php.net/get/opentelemetry-1.5.0.tgz /tmp/hooks.tgz
RUN tar -xzf /tmp/hooks.tgz --strip-components=1 opentelemetry-1.5.0 \
    && phpize && ./configure && make -j2

FROM ${PHP_IMAGE}

WORKDIR /opt/markolens
COPY --from=hooks /tmp/hooks/modules/opentelemetry.so /tmp/hooks/LICENSE ./hooks/
RUN echo 'extension=/opt/markolens/hooks/opentelemetry.so' > "$PHP_INI_DIR/conf.d/markolens-hooks.ini" \
    && php -r 'if (!function_exists("OpenTelemetry\\Instrumentation\\hook")) exit(1);'
COPY --chmod=0644 LICENSE ./
COPY --from=pcov /opt/pcov/pcov.so /opt/pcov/LICENSE ./pcov/
COPY --from=pcov /opt/php-coverage/ /opt/php-coverage/
COPY --from=report /opt/report/ /opt/report/
RUN printf '%s\n' 'extension=/opt/markolens/pcov/pcov.so' 'pcov.enabled=1' 'pcov.directory=/app' 'pcov.large_codebase=0' > "$PHP_INI_DIR/conf.d/markolens-pcov.ini" \
    && php /opt/php-coverage/verify.php /opt/report/vendor/autoload.php
# Keep the template library separate from the PHP report autoloader.
COPY --from=tools /tools/ ./
COPY --from=javascript /usr/local/bin/node /usr/local/bin/
COPY --from=javascript /tools/node_modules/ ./node_modules/
# Keep the locked Core dependency tree separate from the instrumenter's packages.
COPY --from=core /tools/node_modules/ /opt/node_modules/
COPY --chmod=0644 javascript/*.cjs ./
COPY --chmod=0644 src/*.php ./
WORKDIR /app
USER 1000:1000
CMD ["sh", "-ec", "php /opt/markolens/inventory.php && node /opt/markolens/prepare.cjs && exec php -S 0.0.0.0:8080 -t public /opt/markolens/router.php"]
