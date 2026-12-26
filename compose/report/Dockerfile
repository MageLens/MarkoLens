# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

FROM node:24.22.3-bookworm-slim@sha256:873f586f3794f52281bd039bf02c048a0be08fde619338f9941bad1eb6b34530 AS runtime
WORKDIR /tools

FROM runtime AS tools
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --omit=optional --ignore-scripts --no-audit --no-fund

FROM scratch AS core
COPY --from=tools /tools/node_modules/@magelens/core/ /

FROM runtime
COPY --from=tools /tools/node_modules/mustache/ ./node_modules/mustache/
COPY --from=tools /tools/node_modules/istanbul-lib-coverage/ ./node_modules/istanbul-lib-coverage/
COPY --from=core /istanbul-coverage/v1/ ./node_modules/@magelens/core/istanbul-coverage/v1/
COPY --from=core /package.json /LICENSE ./node_modules/@magelens/core/
COPY --from=core /shared-coverage/lib/ ./node_modules/@magelens/core/shared-coverage/lib/
COPY --from=core /shared-coverage/assets/ ./node_modules/@magelens/core/shared-coverage/assets/
COPY --from=core /shared-coverage/templates/ ./node_modules/@magelens/core/shared-coverage/templates/
COPY --chmod=0644 render.cjs ./
USER node
ENTRYPOINT ["node", "/tools/render.cjs"]
