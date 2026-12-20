# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

ARG PHP_IMAGE=php:8.6-cli-bookworm@sha256:2f60422782f43c2c09507de56c8e9085aebcde8c8316b32332520383802115c4
FROM composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS tools
WORKDIR /tools
COPY composer.json composer.lock ./
RUN composer install --prefer-dist --no-dev --no-plugins --no-scripts --no-interaction --no-progress

# Use the same native PHP hooks as MageLens. Build against the runtime ABI.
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
# Load only the shared parser. Marko supplies its own Twig engine and extensions.
COPY --from=tools /tools/vendor/magelens/twig-code-coverage/src/ ./twig-code-coverage/
COPY --chmod=0644 src/*.php ./
WORKDIR /app
USER 1000:1000
CMD ["sh", "-ec", "php /opt/markolens/inventory.php && exec php -S 0.0.0.0:8080 -t public /opt/markolens/router.php"]
