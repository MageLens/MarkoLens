# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

core_version=0.14.1
core_sha512=19cf761b713de2cf5fc5dc877e958238224ed700840a55ff11503c545f51b84f0399e4d8a334ffb9c5ebb6e3a1fcbd101190fab0217af5bf7eed8e56366b6b38

verify_checkout() {
    core_verify_compose_containers "$1"
}

load_compose_project() {
    local loader_sha512 loader_file loader checksum
    # Pin the first shell module independently so even the configuration reader
    # can run before installation. Source only the exact text that was verified.
    loader_sha512=609b5ba35854170ef0af29fa71b4d973c5265d96997e4fc65180eaf612b36cc42a358d049586581967b66526359d25ce0c6d7fe794b3da2f3986c3674efcfe08
    loader_file="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/bootstrap/$loader_sha512"
    loader=$(cat "$loader_file" 2>/dev/null || curl -fsSL --retry 2 --max-time 60 "https://raw.githubusercontent.com/MageLens/Core/v0.14.1/dependency-config/v1/index.sh") &&
        checksum=$(openssl dgst -sha512 <<< "$loader") &&
        [[ ${checksum##* } == "$loader_sha512" ]] &&
        source /dev/stdin <<< "$loader" &&
        core_cache_loader "$loader_file" "$loader" &&
        core_select_package "$core_version" "$core_sha512" '' curl && load_compose
}

load_compose_project || {
    echo 'Unable to load the pinned demo and session tools. Verify network access and the Core bootstrap cache.' >&2
    exit 1
}
