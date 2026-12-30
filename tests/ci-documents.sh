#!/usr/bin/env bash
set -euo pipefail
if [[ $# == 0 ]]; then
    [[ "$GITHUB_ACTIONS" == true && "$RUNNER_ENVIRONMENT" == github-hosted && "$RUNNER_OS" == Linux &&
        "$GITHUB_REPOSITORY" == SurfacePHP/surface && "$GITHUB_REF_NAME" == ci/v1-documents && "$UID" -ne 0 ]]
    exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
        /usr/sbin/ip link set lo up
        exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
            --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
    ' ci "$UID" "$(id -g)" "HOME=$HOME" "PATH=$PATH" "LANG=C.UTF-8" \
        /bin/bash "$0" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 1 && "$UID" -ne 0 && "$(readlink /proc/self/ns/net)" != "$1" ]]
SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
export SURFACE_TEST_LOOPBACK_NS
bash tests/loopback-only.sh true
umask 077
export COMPOSER_DISABLE_NETWORK=1 CARGO_NET_OFFLINE=true OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1
export SURFACE_TEST_XVFB=/usr/bin/Xvfb
mkdir observations
status=0
for trial in 1 2 3; do
    out="$PWD/observations/$trial"
    php tests/acceptance.php "$PWD/candidate/release" --platform linux --report "$out" \
        --profile plugins --profiles-only --package files || status=1
    jq -c '.tests["profile/documents"] | {status,reason}' "$out/results.json"
    dir="$out/profiles/documents"
    for file in "$dir"/{multi,partial,retry,total}.png "$dir"/documents.jsonl; do
        if [[ -f "$file" ]]; then sha256sum "$file"; fi
    done
    if [[ -f "$dir/documents.jsonl" ]]; then jq -c . "$dir/documents.jsonl"; fi
done
exit "$status"
