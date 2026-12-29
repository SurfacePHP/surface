#!/usr/bin/env bash
set -euo pipefail
[[ "$UID" != 0 && "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface ]]
exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
    /usr/sbin/ip link set lo up
    exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
        --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
' isolated "$UID" "$(id -g)" "HOME=$HOME" "PATH=$PATH" "LANG=C.UTF-8" "RUNNER_TEMP=$RUNNER_TEMP" \
    "COMPOSER_DISABLE_NETWORK=1" "CARGO_NET_OFFLINE=true" "OMP_THREAD_LIMIT=1" "MAGICK_THREAD_LIMIT=1" \
    "SURFACE_TEST_XVFB=/usr/bin/Xvfb" /bin/bash -euc '
    [[ "$UID" != 0 && "$(readlink /proc/self/ns/net)" != "$1" && "$(ip -o link show | cut -d: -f2)" == " lo" &&
        -z "$(ip route show)" ]]
    umask 077
    destination="$RUNNER_TEMP/measure"
    mkdir "$destination"
    for version in 5 6; do
        dir="$RUNNER_TEMP/bench$version"
        kit="$dir/linux-sdk/data/release"
        install="$dir/Surface SDK Ω"
        mkdir "$dir/home"
        HOME="$dir/home" SURFACE_INSTALL_DIR="$install" sh "$kit/install.sh" --from "$kit"
        [[ "$("$install/surface" --version)" == "SurfacePHP 1.0.0-rc.$version" ]]
        cp "$dir/verified/bench$version.json" "$destination/"
        cp "$dir/verified/linux-sdk-receipt.json" "$destination/receipt$version.json"
    done
    # Counterbalance order. Each block has its own Xvfb, profile, build and watcher.
    for pair in 1-5 2-6 3-6 4-5; do
        export SURFACE_SDK="$RUNNER_TEMP/bench${pair#*-}/Surface SDK Ω/surface"
        php ../observer/scripts/rc6-performance.php "$destination" "$pair"
    done
    php ../observer/scripts/rc6-performance.php "$destination" compare
' bench "$(readlink /proc/self/ns/net)"
