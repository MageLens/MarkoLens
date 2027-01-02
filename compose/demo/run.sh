#!/usr/bin/env bash
# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

set -euo pipefail
prepare_demo() {
driver=$1 runner=$2 revision=$3
case "$driver" in twig|latte) ;; *) echo 'Unknown demo driver' >&2; exit 2 ;; esac
declare -F core_runner_name >/dev/null || source bin/checkout.sh
suite=$(core_runner_name "$runner")
if [[ ! $revision =~ ^[0-9a-f]{40}$ || $revision != "$(cat demo/samples.commit)" ]]; then
    echo "The pinned tests changed. Rerun ./install.sh --demo --$driver --$runner." >&2
    exit 1
fi

source demo/chrome.sh
export MARKO_RUNNER="$runner" MARKO_SUITE="$PWD/.runtime/$revision/Test/$suite"
if [[ ! -f "$MARKO_SUITE/package-lock.json" || ! -f "$MARKO_SUITE/fixtures/example/composer.json" ||
      ! -f "$MARKO_SUITE/fixtures/public/drafts.js" ]]; then
    echo "Missing $suite demo files. Rerun ./install.sh --demo --$driver --$runner." >&2
    exit 1
fi
echo "Selected Marko Admin Panel demo ($driver, $suite)."
if [[ -n ${MARKO_APP:-} ]]; then
    echo 'The selected demo uses a temporary application and ignores MARKO_APP.'
fi
export MARKOLENS_UID="$(id -u)" MARKOLENS_GID="$(id -g)" MARKOLENS_PORT=0
work=$(mktemp -d "$PWD/.runtime/coverage.XXXXXXXX")
export MARKO_RUNNER_CONTEXT="$work/runner"
export MARKO_APP="$work/app" COMPOSE_PROJECT_NAME="markolens-demo-$(basename "$work" | tr '[:upper:].' '[:lower:]-')"
compose=(docker compose -f compose.yaml -f demo/compose.yaml)
trap 'rm -rf -- "$work"; core_release_workflow_lock' EXIT
core_docker_preflight
verify_checkout .
cleanup() {
    "${compose[@]}" --profile report down --timeout 1 --volumes --rmi local || true
    rm -rf -- "$work"
    core_release_workflow_lock
}
trap cleanup EXIT

# Docker cannot create a nested tmpfs mount point inside the read-only /app bind.
# Keep both mount points empty until discovery has selected a suite.
mkdir -p "$MARKO_APP"/{database,storage}
# The demo uses the CLI from our Core-compatible lock, never the sample project's standalone binary.
mkdir -p "$MARKO_RUNNER_CONTEXT/.runtime/template-package"
cp report/package{,-lock}.json "$MARKO_RUNNER_CONTEXT/"
docker build --target core --output "type=local,dest=$MARKO_RUNNER_CONTEXT/.runtime/core" report
"${compose[@]}" build runner
# The normal runner shares the web container's network. Probe the native
# suite offline in a one-off runner before starting either service.
"${compose[@]}" -f demo/discovery.yaml run --rm --no-deps -T -w /workspace/suite runner \
    node - "$runner" /app/database/selection.json < demo/discover.cjs
}

run_demo() {
mkdir -p "$MARKO_APP"/{app,public} .runtime/composer-cache
cp -R demo/config "$MARKO_APP/"
cp -R "$MARKO_SUITE/fixtures/example" "$MARKO_APP/app/"
cp "$MARKO_SUITE/fixtures/public/drafts.js" "$MARKO_APP/public/"
cp "demo/$driver"/composer.{json,lock} "$MARKO_APP/"
"${compose[@]}" build web report
docker run --rm --user "$MARKOLENS_UID:$MARKOLENS_GID" -e COMPOSER_HOME=/tmp -e COMPOSER_CACHE_DIR=/cache \
    -v "$MARKO_APP:/app" -v "$PWD/.runtime/composer-cache:/cache" \
    composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 \
    install --no-interaction --no-plugins --no-scripts --no-dev --no-progress --prefer-dist

if ! "${compose[@]}" up -d --no-build --wait --wait-timeout 90 web runner; then
    "${compose[@]}" logs web runner >&2
    exit 1
fi
"${compose[@]}" exec -T runner node /opt/magelens/browser-smoke.cjs
if [[ $runner == cypress ]]; then
    "${compose[@]}" exec -T runner node /opt/magelens/regressions/run.cjs /app/database
fi
"${compose[@]}" exec -T web php vendor/bin/marko db:migrate --generate --no-interaction
MARKO_EDITOR_PASSWORD=$("${compose[@]}" exec -T web php -r 'echo bin2hex(random_bytes(24));')
export MARKO_EDITOR_PASSWORD
echo "Running $suite on Marko Admin Panel ($driver)"
"${compose[@]}" exec -T -w /workspace/suite -e MARKO_EDITOR_PASSWORD runner \
    node - "$runner" /app/database/selection.json < demo/execute.cjs || {
        local status=$?
        "${compose[@]}" logs web >&2 || echo 'Cannot read web logs.' >&2
        return "$status"
    }
"${compose[@]}" exec -T web php < demo/verify.php
./bin/report coverage
if [[ $runner == cypress ]]; then
    cp "$MARKO_APP/database/cypress-runner-results.json" coverage/
else
    rm -f coverage/cypress-runner-results.json
fi
cp "$MARKO_APP/vendor/marko/admin-panel-$driver/LICENSE" coverage/combined/marko-templates.LICENSE
cp "$MARKO_APP/vendor/marko/admin-panel/LICENSE" coverage/combined/marko-admin-panel.LICENSE
printf 'Open file://%s/coverage/index.html\n' "$PWD"
}
if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    prepare_demo "$@"
    run_demo
fi
