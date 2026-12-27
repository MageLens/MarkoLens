#!/usr/bin/env bash
# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

set -euo pipefail
cd "$(dirname "$0")"

usage() {
    echo 'Usage: MARKO_APP=/absolute/project ./install.sh'
    echo '       ./install.sh --demo [--twig | --latte] [--cypress | --playwright]'
}

driver='' options=()
for flag in "$@"; do
    case "$flag" in
        --help|-h) usage; exit 0 ;;
        --demo|--cypress|--playwright) options+=("$flag") ;;
        --twig|--latte)
            if [[ -n $driver && $driver != "${flag#--}" ]]; then usage >&2; exit 2; fi
            driver=${flag#--} ;;
        *) usage >&2; exit 2 ;;
    esac
done

if [[ -z ${MARKO_APP:-} && " ${options[*]-} " != *' --demo '* ]]; then usage >&2; exit 2; fi
source bin/profile.sh
core_install_options ${options[@]+"${options[@]}"} || { usage >&2; exit 2; }
if [[ $CORE_KIND == demo ]]; then
    exec ./bin/install-demo "${driver:-twig}" "$CORE_RUNNER"
fi
if [[ -n $driver || ${#options[@]} != 0 ]]; then usage >&2; exit 2; fi
validate_application "$MARKO_APP"
lock_workflow .
core_docker_preflight
export MARKOLENS_UID="${MARKOLENS_UID:-$(id -u)}" MARKOLENS_GID="${MARKOLENS_GID:-$(id -g)}"
project=$(resolve_project docker compose)
export COMPOSE_PROJECT_NAME="$project"
verify_checkout .
docker compose build web report
verify_checkout .
# From this point even a failed command can leave a different web container.
# Keep the previous profile, but block this project until a complete install.
pending=".runtime/$project.installing"
: > "$pending"
docker compose up -d --force-recreate --wait web
address=$(docker compose port web 8080)
valid_address "$address" || { echo 'Cannot determine the application server address.' >&2; exit 1; }
save_profile "app $project $address" application "$CORE_RUNNER" external "$(cd -- "$MARKO_APP" && pwd -P)"
rm -- "$pending"
printf 'Run your tests for %s against http://%s\n' "$MARKO_APP" "$address"
export_instructions "$MARKO_APP" "$project"
