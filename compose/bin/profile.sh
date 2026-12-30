# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

source "$(dirname "${BASH_SOURCE[0]}")/checkout.sh"

lock_workflow() {
    core_lock_checkout "$1"
}

no_installation() {
    echo 'No installation selected. Run MARKO_APP=/absolute/project ./install.sh for your application or ./install.sh --demo for the demo.' >&2
    exit 1
}

validate_application() {
    if [[ $1 != /* || $1 == *$'\n'* || $1 == *$'\r'* ||
          ! -d $1/public || ! -d $1/storage || ! -f $1/vendor/autoload.php ]]; then
        echo 'Set MARKO_APP to an absolute path with public/, storage/ and vendor/autoload.php, then run ./install.sh.' >&2
        exit 1
    fi
}

valid_address() {
    [[ $1 =~ ^127[.]0[.]0[.]1:([1-9][0-9]{0,4})$ && ${BASH_REMATCH[1]} -le 65535 ]]
}

require_available() {
    if [[ -e "$1/.runtime/$2.installing" ]]; then
        echo "Application session unavailable for Compose project $2. Rerun COMPOSE_PROJECT_NAME=$2 MARKO_APP=/absolute/project ./install.sh." >&2
        exit 1
    fi
}

export_instructions() {
    printf 'Before stopping it, export cumulative coverage with MARKO_APP=%q COMPOSE_PROJECT_NAME=%q ./bin/report\n' "$1" "$2"
}

# Keep the adapter settings and the Core profile in one atomic selection.
# Only the first line belongs to MarkoLens. Core validates the rest.
read_profile() {
    core_read_profile "$1/.runtime/install-profile" '' '' extended || no_installation
    adapter_profile_settings "$1"
}

adapter_legacy_session() {
    local app='^v1 app ([^ ]+) ([^ ]+) (/.*)$'
    local demo='^v1 demo (twig|latte) ([^ ]+) ([0-9a-f]{40})$'
    if [[ $1 =~ $app ]]; then
        CORE_KIND=application CORE_SESSION=external CORE_TARGET=${BASH_REMATCH[3]} CORE_RUNNER=cypress
        local legacy_project=${BASH_REMATCH[1]} legacy_address=${BASH_REMATCH[2]}
        core_valid_compose_project "$legacy_project" && valid_address "$legacy_address"
    elif [[ $1 =~ $demo ]]; then
        CORE_KIND=demo CORE_SESSION=managed CORE_TARGET=$(pwd -P) CORE_RUNNER=${BASH_REMATCH[2]}
    else return 1; fi
}

adapter_session_settings() {
    local settings=$CORE_SETTINGS
    local app='^v2 app ([^ ]+) ([^ ]+)$'
    local demo='^v2 demo (twig|latte) ([0-9a-f]{40})$'
    if [[ $CORE_SESSION == external && $settings =~ $app ]]; then
        mode=app project=${BASH_REMATCH[1]} address=${BASH_REMATCH[2]} target=$CORE_TARGET
        core_valid_compose_project "$project" && valid_address "$address"
    elif [[ $CORE_KIND == demo && $settings =~ $demo ]]; then
        mode=demo driver=${BASH_REMATCH[1]} revision=${BASH_REMATCH[2]} runner=$CORE_RUNNER
    else return 1; fi
}

adapter_profile_settings() {
    local root=${1:-.}
    adapter_session_settings || no_installation
    if [[ $mode == app ]]; then
        require_available "$root" "$project"
        validate_application "$target"
        if [[ -n ${MARKO_APP:-} && ! $MARKO_APP -ef $target ]]; then
            echo "MARKO_APP differs from the installed application ($target). Run ./install.sh to switch applications." >&2
            exit 1
        fi
    else
        CORE_REMEDY="Rerun ./install.sh --demo --$driver --${CORE_REQUESTED_RUNNER:-$runner}."
        core_assert_target demo "$(cd "$root" && pwd -P)" || no_installation
    fi
}

save_profile() {
    core_save_profile .runtime/install-profile "$2" "$3" "$4" "$5" "v2 $1"
}
