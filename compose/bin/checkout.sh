# Copyright (c)  MageLens
# SPDX-License-Identifier: Elastic-2.0
# License: see LICENSE in the repository root.

core_version=0.14.0
core_revision=75d5680903f7e64b3abf33e17b3e6a3f6c234e08
core_sha512=f32eb41e9cf4a77773865f62648f9565fe6cbda265b722c89c167fd59d20d11c893e9b03b561a8976795e3a1bd473a2314d6a50a9f549761cbbdbb30a4b87008

verify_checkout() {
    core_verify_compose_containers "$1"
}

load_compose_project() {
    local loader_sha512 loader_file loader checksum
    # Pin the first shell module independently so even the configuration reader
    # can run before installation. Source only the exact text that was verified.
    loader_sha512=4067ffa11058faf4e0c4bc170ca0a90387e7bfc1570fd45278c0b37fc9d14892e26c701e69f20a2581fc1249e638e6347a0717624ef36075319d31a8dd1cab6f
    loader_file="${XDG_CACHE_HOME:-$HOME/.cache}/magelens/bootstrap/$loader_sha512"
    loader=$(cat "$loader_file" 2>/dev/null || curl -fsSL --retry 2 --max-time 60 "https://raw.githubusercontent.com/MageLens/Core/75d5680903f7e64b3abf33e17b3e6a3f6c234e08/dependency-config/v1/index.sh") &&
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
