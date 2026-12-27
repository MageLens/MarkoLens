# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

# The standalone installer needs Core before it builds any project images.
# Share MageLens's cache and verify the npm lock's SHA-512 before sourcing code.
core_version=0.11.0
core_sha512=3af63a1ba2b4cea4b2fe5cb498555564205bba5e6fc3c1d5317c771f9fa7eeebf4d42da6de248dbc9045a5f4f59852b4b40d71b9e64b89d40eeb8717e04d2d5d

load_compose_project() {
    local cache="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/core" archive temporary='' digest script
    archive="$cache/$core_sha512.tar.gz"
    if [[ ! -f $archive ]]; then
        mkdir -p "$cache"
        temporary=$(mktemp "$cache/download.XXXXXXXX")
        if ! curl -fsSL --retry 2 --max-time 60 -o "$temporary" \
            "https://codeload.github.com/MageLens/Core/tar.gz/refs/tags/v$core_version"; then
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
    script=$(tar -xOzf "$archive" "Core-$core_version/compose-project/v1/index.sh")
    source /dev/stdin <<< "$script"
}

load_compose_project

verify_checkout() {
    local checkout
    checkout=$(cd -- "$1" && pwd -P)
    # Core v0.11.0's public wrapper also checks a persistent database volume.
    # MarkoLens only has Compose containers (MageLens/Core#18).
    _core_check_compose_containers "$checkout"
}
