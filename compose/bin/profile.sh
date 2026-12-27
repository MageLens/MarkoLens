# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

source "$(dirname "${BASH_SOURCE[0]}")/checkout.sh"

lock_workflow() {
    mkdir -p "$1/.runtime"
    core_acquire_workflow_lock "$1/.runtime/workflow.lock"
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

# Let Compose resolve the name, including .env and directory defaults.
resolve_project() {
    local name
    name=$("$@" config --environment | sed -n 's/^COMPOSE_PROJECT_NAME=//p') || return 1
    if [[ ! $name =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
        echo 'Cannot determine the Compose project. Set COMPOSE_PROJECT_NAME and retry.' >&2
        return 1
    fi
    printf '%s\n' "$name"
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
    local root=$1 profile=$1/.runtime/install-profile settings payload
    local app='^v2 app ([a-z0-9][a-z0-9_-]*) ([^ ]+)$'
    local demo='^v2 demo (twig|latte) ([0-9a-f]{40})$'
    [[ -f $profile && ! -L $profile ]] || no_installation
    IFS= read -r settings < "$profile" || no_installation
    payload=$(mktemp "$root/.runtime/profile.XXXXXXXX")
    if ! tail -n +2 "$profile" > "$payload" || ! core_read_profile "$payload" ||
       ! { printf '%s\n' "$settings"; cat "$payload"; } | cmp -s - "$profile"; then
        rm -f -- "$payload"
        no_installation
    fi
    rm -- "$payload"
    if [[ $CORE_SESSION == external && $settings =~ $app ]]; then
        mode=app project=${BASH_REMATCH[1]} address=${BASH_REMATCH[2]} target=$CORE_TARGET
        valid_address "$address" || no_installation
        require_available "$root" "$project"
        validate_application "$target"
        if [[ -n ${MARKO_APP:-} && ! $MARKO_APP -ef $target ]]; then
            echo "MARKO_APP differs from the installed application ($target). Run ./install.sh to switch applications." >&2
            exit 1
        fi
    elif [[ $CORE_KIND == demo && $settings =~ $demo ]]; then
        mode=demo driver=${BASH_REMATCH[1]} revision=${BASH_REMATCH[2]} runner=$CORE_RUNNER
        [[ $CORE_TARGET == "$(cd "$root" && pwd -P)" ]] || no_installation
    else
        no_installation
    fi
}

save_profile() (
    local pending
    [[ ! -d .runtime/install-profile ]] || no_installation
    pending=$(mktemp -d .runtime/profile.XXXXXXXX)
    trap 'rm -rf -- "$pending"' EXIT
    core_save_profile "$pending/core" "$2" "$3" "$4" "$5"
    { printf 'v2 %s\n' "$1"; cat "$pending/core"; } > "$pending/selection"
    mv "$pending/selection" .runtime/install-profile
)
