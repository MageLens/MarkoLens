# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

core_version=0.14.0
core_revision=0d30e08744d87749991eaa192b11affad1a17f3a
core_sha512=bf10010dab15023ad105a3053b9a65c0c4a214b1620360df81624cdc0d58778dcfd69f945cd59dca5ff6601c233f347a68c58002e6a2cf50f21f76fc908f7d73

verify_checkout() {
    core_verify_compose_containers "$1"
}

load_compose_project() {
    local loader_sha512 loader_file loader checksum
    # Pin the first shell module independently so even the configuration reader
    # can run before installation. Source only the exact text that was verified.
    loader_sha512=609b5ba35854170ef0af29fa71b4d973c5265d96997e4fc65180eaf612b36cc42a358d049586581967b66526359d25ce0c6d7fe794b3da2f3986c3674efcfe08
    loader_file="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/bootstrap/$loader_sha512"
    loader=$(cat "$loader_file" 2>/dev/null || curl -fsSL --retry 2 --max-time 60 "https://raw.githubusercontent.com/MageLens/Core/0d30e08744d87749991eaa192b11affad1a17f3a/dependency-config/v1/index.sh") &&
        checksum=$(openssl dgst -sha512 <<< "$loader") &&
        [[ ${checksum##* } == "$loader_sha512" ]] &&
        source /dev/stdin <<< "$loader" &&
        core_cache_loader "$loader_file" "$loader" &&
        core_select_package "$core_version" "$core_sha512" "$core_revision" curl && load_compose
}

load_compose_project || {
    echo 'Unable to load the pinned demo and session tools. Verify network access and the Core bootstrap cache.' >&2
    exit 1
}
