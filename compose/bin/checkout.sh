# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

core_version=0.14.0
core_revision=077fbe5881764e7423d3c74edf6c2fd8714e1963
core_sha512=f39ac7e39789ea243860c34beee3b60157f831a9ff1c75bc800e3739b0d307874b27a0a658ad3162005ef381c03e75b8c013f55f77c70c5c32e4bf3e6b51b48c

verify_checkout() {
    core_verify_compose_containers "$1"
}

load_compose_project() {
    local loader_sha512 loader_file loader checksum
    # Pin the first shell module independently so even the configuration reader
    # can run before installation. Source only the exact text that was verified.
    loader_sha512=4067ffa11058faf4e0c4bc170ca0a90387e7bfc1570fd45278c0b37fc9d14892e26c701e69f20a2581fc1249e638e6347a0717624ef36075319d31a8dd1cab6f
    loader_file="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/bootstrap/$loader_sha512"
    loader=$(cat "$loader_file" 2>/dev/null || curl -fsSL --retry 2 --max-time 60 "https://raw.githubusercontent.com/MageLens/Core/077fbe5881764e7423d3c74edf6c2fd8714e1963/dependency-config/v1/index.sh") &&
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
