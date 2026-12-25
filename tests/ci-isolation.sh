#!/usr/bin/env bash
# Verify the hosted namespace path locally without touching the host network.
set -euo pipefail
script="$(cd -- "$(dirname -- "$0")" && pwd)/loopback-only.sh"
deny() {
    if "$@"; then
        echo 'Accepted an unverified network namespace' >&2
        exit 1
    fi
}
deny env SURFACE_TEST_LOOPBACK_NS=invalid bash "$script" true
# Recreate the hosted runner's setup in a new user namespace. The usual
# local wrapper has already dropped the capabilities setpriv needs.
unshare --map-current-user --net --keep-caps bash -euc '
    [[ "$(readlink /proc/self/ns/net)" != "$2" && "$(ip -o link show | cut -d: -f2)" == " lo" ]]
    ip link set lo up
    export SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
    if bash "$1" true; then
        echo "Unrestricted process accepted" >&2
        exit 1
    fi
    exec setpriv --no-new-privs --bounding-set=-all --inh-caps=-all --ambient-caps=-all -- \
        bash "$1" bash -euc '"'"'
            [[ "$(readlink /proc/self/ns/net)" == "$SURFACE_TEST_LOOPBACK_NS" ]]
            echo "Verified loopback-only child without privilege escalation"
        '"'"'
' check "$script" "$(readlink /proc/self/ns/net)"
