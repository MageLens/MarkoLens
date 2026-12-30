# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

# The standalone installer needs Core before it builds any project images.
# Share MageLens's cache and verify the npm lock's SHA-512 before sourcing code.
core_version=0.13.0
core_sha512=cdf55c3ac982cffbaa4edd95d4aa1e04a9b6983e3b7a47472b6b507ad7cf25120cdef16b89a7564538bc9d245084fdb0d6e37e7d21d1d875b619fc98b2b2f63b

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
    script=$(tar -xOzf "$archive" "Core-$core_version/compose-project/v1/index.sh" \
        "Core-$core_version/coverage-command/v1/command.sh")
    source /dev/stdin <<< "$script"
}

load_compose_project

verify_checkout() {
    local checkout
    checkout=$(cd -- "$1" && pwd -P)
    core_verify_compose_containers "$checkout"
}
