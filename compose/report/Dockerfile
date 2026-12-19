# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

FROM node:24.22.3-bookworm-slim@sha256:873f586f3794f52281bd039bf02c048a0be08fde619338f9941bad1eb6b34530 AS runtime
WORKDIR /tools

FROM runtime AS dependencies
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund

# Use the same directory and source pages as MageLens. Extract only the report modules they import.
ADD --checksum=sha256:d54c97a3bf7452c062f48630b0a02aa58b4c355af0ee2e4ad8720e6d7ffb2df8 https://codeload.github.com/MageLens/MageLens/tar.gz/refs/tags/v1.11.1 /tmp/magelens.tar.gz
RUN mkdir magelens && tar -xzf /tmp/magelens.tar.gz -C magelens --strip-components=3 \
    MageLens-1.11.1/compose/bin/combined-report \
    MageLens-1.11.1/compose/bin/report-views/collectors.cjs \
    MageLens-1.11.1/compose/bin/share-report-source.cjs \
    MageLens-1.11.1/compose/bin/project.cjs && \
    tar -xzf /tmp/magelens.tar.gz -C magelens --strip-components=2 MageLens-1.11.1/compose/LICENSE

FROM runtime
COPY --from=dependencies /tools/magelens/ ./magelens/
COPY --from=dependencies /tools/node_modules/mustache/ ./node_modules/mustache/
COPY --from=dependencies /tools/node_modules/@magelens/core/package.json /tools/node_modules/@magelens/core/LICENSE ./node_modules/@magelens/core/
COPY --from=dependencies /tools/node_modules/@magelens/core/shared-coverage/lib/ ./node_modules/@magelens/core/shared-coverage/lib/
COPY --from=dependencies /tools/node_modules/@magelens/core/shared-coverage/assets/ ./node_modules/@magelens/core/shared-coverage/assets/
COPY --from=dependencies /tools/node_modules/@magelens/core/shared-coverage/templates/ ./node_modules/@magelens/core/shared-coverage/templates/
COPY --chmod=0644 render.cjs ./
USER node
ENTRYPOINT ["node", "/tools/render.cjs"]
