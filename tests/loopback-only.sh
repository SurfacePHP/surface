#!/usr/bin/env bash
set -euo pipefail

# Run a local acceptance command without occupying ports on the host. A new
# network namespace starts with only lo, down. Never change the host network.
[[ $# -gt 0 ]] || { echo "Usage: $0 COMMAND [ARG...]" >&2; exit 2; }
if [[ -n "${SURFACE_TEST_LOOPBACK_NS:-}" ]]; then
    # The hosted runner already entered its own network namespace and
    # irreversibly dropped privileges. It cannot unshare again on Ubuntu.
    [[ $UID -ne 0 && "$(readlink /proc/self/ns/net)" == "$SURFACE_TEST_LOOPBACK_NS" &&
       "$(ip -o link show | cut -d: -f2)" == ' lo' && -z "$(ip route show)" ]] &&
        grep -Eq '^CapBnd:[[:space:]]+0+$' /proc/self/status &&
        grep -Eq '^NoNewPrivs:[[:space:]]+1$' /proc/self/status ||
        { echo 'Unverified loopback namespace' >&2; exit 1; }
    exec "$@"
fi
exec unshare --map-current-user --net --keep-caps bash -euc '
    [[ "$(readlink /proc/self/ns/net)" != "$1" && "$(ip -o link show | cut -d: -f2)" == " lo" ]] ||
        { echo "Expected a private network namespace" >&2; exit 1; }
    shift
    ip link set lo up
    exec setpriv --ambient-caps=-all --inh-caps=-all -- "$@"
' loopback "$(readlink /proc/self/ns/net)" "$@"
