#!/usr/bin/env bash
set -euo pipefail
if [[ $# == 0 ]]; then
    [[ "$GITHUB_ACTIONS" == true && "$RUNNER_ENVIRONMENT" == github-hosted && "$RUNNER_OS" == Linux &&
        "$GITHUB_REPOSITORY" == SurfacePHP/surface && "$GITHUB_REF_NAME" == ci/v1-ime && "$UID" -ne 0 ]]
    exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
        /usr/sbin/ip link set lo up
        exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
            --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
    ' ci "$UID" "$(id -g)" "HOME=$HOME" "PATH=$PATH" "LANG=C.UTF-8" \
        "ANDROID_HOME=$ANDROID_HOME" "JAVA_HOME=$JAVA_HOME" /bin/bash "$0" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 1 && "$UID" -ne 0 && "$(readlink /proc/self/ns/net)" != "$1" && -w /dev/kvm ]]
SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
export SURFACE_TEST_LOOPBACK_NS
bash tests/loopback-only.sh true
umask 077
export COMPOSER_DISABLE_NETWORK=1 OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1
export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" ANDROID_SDK_ROOT="$ANDROID_HOME"
export SURFACE_ANDROID_BOOT_TIMEOUT=480 SURFACE_ANDROID_RAM_MB=1536 SURFACE_ANDROID_EPHEMERAL=1
mkdir observations
status=0
for trial in 1 2 3; do
    out="$PWD/observations/$trial"
    php tests/acceptance.php "$PWD/candidate/release" --platform android --report "$out" \
        --profile plugins --profiles-only --package editor || status=1
    dir="$out/profiles/android-plugins-features/features"
    if [[ -f "$dir/observations.json" ]]; then
        jq 'map_values({status, reason, events: (.events // {} | map_values(length))})' \
            "$dir/observations.json" > "$dir/hand-off.json"
        jq -c '.editors, .plots' "$dir/hand-off.json"
        for file in "$dir"/focus-*.json; do
            if [[ -f "$file" ]]; then jq -c . "$file"; fi
        done
    fi
done
exit "$status"
