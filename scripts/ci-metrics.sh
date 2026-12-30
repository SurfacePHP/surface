#!/usr/bin/env bash
set -euo pipefail
if [[ $# == 0 ]]; then
    [[ "$GITHUB_REPOSITORY" == SurfacePHP/surface && "$GITHUB_REF_NAME" == ci/v1-metrics &&
        "$RUNNER_ENVIRONMENT" == github-hosted && "$UID" != 0 && -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" ]]
    exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
        /usr/sbin/ip link set lo up
        exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
          --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i \
          "SURFACE_TEST_LOOPBACK_NS=$(readlink /proc/self/ns/net)" "${@:3}"
    ' isolated "$UID" "$(id -g)" "PATH=$PATH" "RUNNER_TEMP=$RUNNER_TEMP" LANG=C.UTF-8 TZ=UTC \
        "CARGO_HOME=${CARGO_HOME:-$HOME/.cargo}" "RUSTUP_HOME=${RUSTUP_HOME:-$HOME/.rustup}" \
        CARGO_NET_OFFLINE=true COMPOSER_DISABLE_NETWORK=1 OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1 \
        SURFACE_TEST_XVFB=/usr/bin/Xvfb /bin/bash tests/loopback-only.sh /bin/bash "$0" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 1 && "$UID" != 0 && "$SURFACE_TEST_LOOPBACK_NS" != "$1" &&
    "$SURFACE_TEST_LOOPBACK_NS" == "$(readlink /proc/self/ns/net)" && -z "$(ip route)" ]]
umask 077
base="$RUNNER_TEMP/metrics"
for group in before after; do
    export HOME="$base/$group/home" SURFACE_INSTALL_DIR="$base/$group/Surface SDK Ω"
    mkdir "$HOME"
    sh installer/install.sh --from "$base/$group/release"
    [[ "$("$SURFACE_INSTALL_DIR/surface" --version)" == 'SurfacePHP 1.0.0-rc.6' ]]
    if [[ "$group" == before ]]; then
        [[ ! -e "$SURFACE_INSTALL_DIR/integration-commit" ]]
    else
        [[ "$(cat "$SURFACE_INSTALL_DIR/integration-commit")" == "$(jq -r .after.sha "$base/results/producers.json")" ]]
    fi
    cmp "$SURFACE_INSTALL_DIR/templates/app.php" templates/app.php
done
export HOME="$base/home"
mkdir "$HOME"
php scripts/ci-metrics.php measure
