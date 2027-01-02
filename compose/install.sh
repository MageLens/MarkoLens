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

case ${1:-} in --help|-h) usage; exit 0 ;; esac
source bin/profile.sh
driver=''
adapter_usage() { usage; }
adapter_option() {
    case "$1" in
        --twig|--latte)
            [[ -z $driver || $driver == "${1#--}" ]] || return 1
            driver=${1#--} ;;
        *) return 1 ;;
    esac
}
CORE_INSTALL_FLAGS='demo cypress playwright'
CORE_DEFAULT_RUNNER=cypress
core_installation_command "$@"
if [[ $CORE_KIND == demo ]]; then
    exec ./bin/install-demo "${driver:-twig}" "$CORE_RUNNER" "$CORE_EXPLICIT_RUNNER"
fi
if [[ -z ${MARKO_APP:-} || -n $driver || $CORE_EXPLICIT_RUNNER != 0 ]]; then usage >&2; exit 2; fi
validate_application "$MARKO_APP"
lock_workflow .
# Keep the bind mount, saved profile and export instructions on the same release
# even if a deployment switches the application's symlink during the build.
MARKO_APP=$(cd -P -- "$MARKO_APP" && pwd -P)
export MARKO_APP
# An external session explicitly selects its application, without a managed runner.
core_check_session_replacement .runtime/install-profile application "$MARKO_APP" 1
core_docker_preflight
export MARKOLENS_UID="${MARKOLENS_UID:-$(id -u)}" MARKOLENS_GID="${MARKOLENS_GID:-$(id -g)}"
project=$(core_compose_environment_project docker compose)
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
save_profile "app $project $address" application "$CORE_RUNNER" external "$MARKO_APP"
rm -- "$pending"
printf 'Run your tests for %s against http://%s\n' "$MARKO_APP" "$address"
export_instructions "$MARKO_APP" "$project"
