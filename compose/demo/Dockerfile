# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

# Match MageLens's pinned Chrome for Testing in both native runners.
FROM composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS chrome
ARG TARGETARCH
RUN set -eu; case "$TARGETARCH" in \
        amd64) platform=linux64; digest=6b10f4a9d82f26bff4c2ad4884f3ff955245de7cd8c9ec0745eee485fdd2f4eb ;; \
        arm64) platform=linux-arm64; digest=e843c235a8544e90d5db31d8113d49b3cffc40e57e3701280791a455c2994b5d ;; \
        *) echo "Unsupported Chrome architecture $TARGETARCH" >&2; exit 1 ;; \
    esac; \
    curl -fsSL --retry 3 "https://storage.googleapis.com/chrome-for-testing-public/159.0.8154.112/$platform/chrome-$platform.zip" -o chrome.zip; \
    echo "$digest  chrome.zip" | sha256sum -c -; \
    unzip -q chrome.zip; mv "chrome-$platform" /chrome

FROM node:24.22.3-bookworm-slim@sha256:873f586f3794f52281bd039bf02c048a0be08fde619338f9941bad1eb6b34530 AS node
FROM php:8.6-cli-bookworm@sha256:2f60422782f43c2c09507de56c8e9085aebcde8c8316b32332520383802115c4 AS base
# Native test fixtures boot the installed Marko application through PHP CLI.
COPY --from=node /usr/local/bin/node /usr/local/bin/
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
WORKDIR /suite
COPY --chmod=0644 package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
ENV CI=1 HOME=/tmp/home

FROM base AS cypress
ENV CYPRESS_CACHE_FOLDER=/opt/cypress
RUN apt-get update && apt-get install -y --no-install-recommends \
    libgtk-3-0 libgbm1 libnotify4 libnss3 libxss1 libasound2 libxtst6 libatk-bridge2.0-0 xvfb xauth fonts-liberation \
    && rm -rf /var/lib/apt/lists/* \
    && node_modules/.bin/cypress install && node_modules/.bin/cypress verify
COPY --from=chrome /chrome/ /opt/chrome/
RUN /opt/chrome/chrome --version
COPY fixtures/ ./fixtures/
COPY helpers/ ./helpers/
COPY *.js *.cjs ./
RUN chmod -R a+rX fixtures helpers *.js *.cjs
CMD ["npm", "test", "--", "--browser", "/opt/chrome/chrome", "--reporter", "junit", "--reporter-options", "mochaFile=/app/database/results.xml"]

FROM base AS playwright
ENV CHROME_FOR_TESTING=/opt/chrome/chrome PLAYWRIGHT_JUNIT_OUTPUT_FILE=/app/database/results.xml
RUN node_modules/.bin/playwright install-deps chromium \
    && rm -rf /var/lib/apt/lists/*
COPY --from=chrome /chrome/ /opt/chrome/
RUN /opt/chrome/chrome --version
COPY fixtures/ ./fixtures/
COPY helpers/ ./helpers/
COPY *.js *.cjs ./
RUN chmod -R a+rX fixtures helpers *.js *.cjs
CMD ["npm", "test", "--", "--reporter=list,junit", "--output=/tmp/test-results"]
