# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

core_version=0.14.0
core_revision=5fd6489ee7d7201f079dec8f8c13b3907f03f3c6
core_sha512=395449138922bf64eaf2f0659d2a35ca7a4eb78b76de67f84f28c364db2c0dd9b5ed3e1d43bb13c0534bb40f99f81c9a2aa04f735ac1e727955c9a3e05213468

verify_checkout() {
    core_verify_compose_containers "$1"
}

load_compose_project() {
    local loader_sha512 loader_file loader checksum
    # Pin the first shell module independently so even the configuration reader
    # can run before installation. Source only the exact text that was verified.
    loader_sha512=ab3bfe5a4adfd98048ebd90ca1a46d41e685112c11843bcdcedb270f6edb96b7e32df4db715afb3f1b20e6380dc19ddd75f62864f1563bbbc0b7e63d98680954
    loader_file="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/bootstrap/$loader_sha512"
    loader=$(cat "$loader_file" 2>/dev/null || curl -fsSL --retry 2 --max-time 60 "https://raw.githubusercontent.com/MageLens/Core/5fd6489ee7d7201f079dec8f8c13b3907f03f3c6/dependency-config/v1/index.sh") &&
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
