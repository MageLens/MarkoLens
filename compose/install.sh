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

demo=false driver='' runner=''
for flag in "$@"; do
    case "$flag" in
        --help|-h) usage; exit 0 ;;
        --demo) demo=true ;;
        --twig|--latte)
            if [[ -n $driver && $driver != "${flag#--}" ]]; then usage >&2; exit 2; fi
            driver=${flag#--} ;;
        --cypress|--playwright)
            if [[ -n $runner && $runner != "${flag#--}" ]]; then usage >&2; exit 2; fi
            runner=${flag#--} ;;
        *) usage >&2; exit 2 ;;
    esac
done

if "$demo"; then
    exec ./bin/install-demo "${driver:-twig}" "${runner:-cypress}"
fi
if [[ -n $driver || -n $runner || -z ${MARKO_APP:-} ]]; then usage >&2; exit 2; fi
source bin/profile.sh
validate_application "$MARKO_APP"
mkdir -p .runtime
export MARKOLENS_UID="${MARKOLENS_UID:-$(id -u)}" MARKOLENS_GID="${MARKOLENS_GID:-$(id -g)}"
project=$(resolve_project docker compose)
export COMPOSE_PROJECT_NAME="$project"
source bin/checkout.sh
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
save_profile "app $project $address $MARKO_APP"
rm -- "$pending"
printf 'Run your tests for %s against http://%s\n' "$MARKO_APP" "$address"
export_instructions "$MARKO_APP" "$project"
