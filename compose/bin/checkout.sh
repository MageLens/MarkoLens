# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

# The standalone installer needs Core before it builds any project images.
# Share MageLens's cache and verify the npm lock's SHA-512 before sourcing code.
core_version=0.13.0
core_revision=af09d9eafc3f9c26169380066d27d5a512467e7a
core_sha512=5a37aa6e3b2993653dfdf7f249e3bc1c97fb5b67b9ceb2622d4b5aef4d96b42690433cdb1ee789af582f1af5c6a0ea4f9a6deeb8b6eab6e919c277d9bc37d977

load_compose_project() {
    local cache="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/core" archive temporary='' digest script
    archive="$cache/$core_sha512.tar.gz"
    if [[ ! -f $archive ]]; then
        mkdir -p "$cache"
        temporary=$(mktemp "$cache/download.XXXXXXXX")
        if ! curl -fsSL --retry 2 --max-time 60 -o "$temporary" \
            "https://codeload.github.com/MageLens/Core/tar.gz/$core_revision"; then
            rm -- "$temporary"
            return 1
        fi
    fi
    digest=$(openssl dgst -sha512 < "${temporary:-$archive}")
    if [[ ${digest##* } != "$core_sha512" ]]; then
        rm -- "${temporary:-$archive}"
        echo 'Core archive checksum mismatch. Retry to download it again.' >&2
        return 1
    fi
    if [[ -n $temporary ]]; then mv "$temporary" "$archive"; fi
    script=$(tar -xOzf "$archive" "Core-$core_revision/compose-project/v1/index.sh" \
        "Core-$core_revision/coverage-command/v1/command.sh")
    source /dev/stdin <<< "$script"
}

load_compose_project

verify_checkout() {
    local checkout
    checkout=$(cd -- "$1" && pwd -P)
    core_verify_compose_containers "$checkout"
}
