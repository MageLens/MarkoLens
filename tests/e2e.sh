#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

work=$(mktemp -d)
export COMPOSE_PROJECT_NAME="markolens-e2e-$$"
export MARKO_APP="$work/app"
export MARKOLENS_UID MARKOLENS_GID
MARKOLENS_UID=$(id -u)
MARKOLENS_GID=$(id -g)
compose=(docker compose -f compose/compose.yaml)
cleanup() {
    "${compose[@]}" down --volumes || true
    rm -rf "$work"
}
trap cleanup EXIT

mkdir "$MARKO_APP"
"${compose[@]}" build
for engine in twig latte; do
    cp -R tests/fixture/. "$MARKO_APP/"
    mkdir -p "$MARKO_APP/storage"
    cp tests/"$engine"/composer.{json,lock} "$MARKO_APP/"
    composer install --working-dir="$MARKO_APP" --no-interaction --no-plugins --no-scripts --no-progress
    if ! "${compose[@]}" up -d --force-recreate --wait --wait-timeout 60; then
        "${compose[@]}" logs
        exit 1
    fi

    url="http://$("${compose[@]}" port web 8080)"
    if ! node tests/scenario.mjs "$engine" "$url" "$work/report" ./compose/bin/report; then
        "${compose[@]}" logs
        exit 1
    fi
    diff -ru tests/fixture/app "$MARKO_APP/app"
    "${compose[@]}" down --volumes
    rm -rf "$MARKO_APP/vendor" "$work/report"
done
