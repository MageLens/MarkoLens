# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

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
