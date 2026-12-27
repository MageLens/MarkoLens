# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

# Every target in this checkout shares one install-profile. Keep the lock in
# the parent shell so a child can install its own cleanup and rollback traps.
lock_workflow() {
    local lock="$1/.runtime/workflow.lock" cleanup
    mkdir -p "$1/.runtime"
    if ! mkdir "$lock" 2>/dev/null; then
        echo "Cannot acquire $lock. Check for an active install or coverage run before removing a stale lock." >&2
        exit 1
    fi
    printf -v cleanup 'rmdir -- %q' "$lock"
    trap "$cleanup" EXIT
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

read_profile() {
    local root=$1 profile=$1/.runtime/install-profile selection
    local reinstall='Run MARKO_APP=/absolute/project ./install.sh for your application or ./install.sh --demo for the demo.'
    local invalid="Invalid or legacy installation profile. $reinstall"
    local demo='^v1 demo (twig|latte) (cypress|playwright) ([0-9a-f]{40})$'
    local app='^v1 app ([a-z0-9][a-z0-9_-]*) ([^ ]+) (/.*)$'

    [[ -f $profile ]] || no_installation
    # Require exactly one record, including when a second target was appended.
    if ! IFS= read -r selection < "$profile" || ! printf '%s\n' "$selection" | cmp -s - "$profile"; then
        echo "$invalid" >&2
        exit 1
    fi
    if [[ $selection =~ $app ]]; then
        mode=app project=${BASH_REMATCH[1]} address=${BASH_REMATCH[2]} target=${BASH_REMATCH[3]}
        valid_address "$address" || { echo "$invalid" >&2; exit 1; }
        require_available "$root" "$project"
        validate_application "$target"
        if [[ -n ${MARKO_APP:-} && ! $MARKO_APP -ef $target ]]; then
            echo "MARKO_APP differs from the installed application ($target). Run ./install.sh to switch applications." >&2
            exit 1
        fi
    elif [[ $selection =~ $demo ]]; then
        mode=demo driver=${BASH_REMATCH[1]} runner=${BASH_REMATCH[2]} revision=${BASH_REMATCH[3]}
    else
        echo "$invalid" >&2
        exit 1
    fi
}

# Both installers commit only after the selected target has succeeded.
save_profile() (
    local pending
    if [[ -d .runtime/install-profile ]]; then
        echo 'Move the directory .runtime/install-profile aside and rerun ./install.sh.' >&2
        exit 1
    fi
    pending=$(mktemp .runtime/install-profile.XXXXXXXX)
    trap 'rm -f -- "$pending"' EXIT
    printf 'v1 %s\n' "$1" > "$pending"
    mv "$pending" .runtime/install-profile
)
