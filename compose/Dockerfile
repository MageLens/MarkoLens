ARG PHP_IMAGE=php:8.6-cli-bookworm@sha256:2f60422782f43c2c09507de56c8e9085aebcde8c8316b32332520383802115c4
FROM ${PHP_IMAGE}

WORKDIR /opt/markolens
COPY --chmod=0644 src/*.php ./
WORKDIR /app
USER 1000:1000
CMD ["sh", "-ec", "php /opt/markolens/inventory.php && exec php -S 0.0.0.0:8080 -t public /opt/markolens/router.php"]
