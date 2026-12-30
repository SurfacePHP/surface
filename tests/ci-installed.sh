#!/usr/bin/env bash
# Exercise only the public kit copied from the Linux job. Nothing in the
# extracted artifact (including the installer) runs with runner privileges.
set -euo pipefail
suite="${1:?Supply an installed SDK test suite}"
case "$suite" in
    desktop|android|apks|native|web|frameworks|plugins) ;;
    android-native|android-web|android-frameworks|android-plugins|android-third-party) ;;
    *) exit 2 ;;
esac
if [[ $# == 1 ]]; then
    [[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted &&
        "$GITHUB_REPOSITORY" == SurfacePHP/surface && "$RUNNER_OS" == Linux && "$UID" -ne 0 ]] ||
        { echo 'This entry point requires a disposable GitHub-hosted Linux runner.' >&2; exit 2; }
    # Use only the privileged network setup on the ephemeral VM. Drop back
    # to the runner with an explicit environment before invoking any tests.
    exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
        /usr/sbin/ip link set lo up
        exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
            --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
    ' ci "$UID" "$(id -g)" "HOME=$HOME" "PATH=$PATH" "LANG=C.UTF-8" "RUNNER_TEMP=$RUNNER_TEMP" \
        "ANDROID_HOME=$ANDROID_HOME" "JAVA_HOME=$JAVA_HOME" "GITHUB_SHA=$GITHUB_SHA" \
        "GITHUB_REF_NAME=$GITHUB_REF_NAME" "GITHUB_ACTIONS=$GITHUB_ACTIONS" \
        "GITHUB_REPOSITORY=$GITHUB_REPOSITORY" "RUNNER_ENVIRONMENT=$RUNNER_ENVIRONMENT" \
        /bin/bash "$0" "$suite" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 2 && "$UID" -ne 0 && "$(readlink /proc/self/ns/net)" != "$2" &&
   "$(ip -o link show | cut -d: -f2)" == ' lo' && "$(ip route show)" == '' ]] ||
   { echo 'Expected an isolated, unprivileged loopback namespace' >&2; exit 1; }
umask 077
identity=("GITHUB_REF_NAME=$GITHUB_REF_NAME" "GITHUB_ACTIONS=$GITHUB_ACTIONS"
    "GITHUB_REPOSITORY=$GITHUB_REPOSITORY" "RUNNER_ENVIRONMENT=$RUNNER_ENVIRONMENT")
unset GITHUB_REF_NAME GITHUB_ACTIONS GITHUB_REPOSITORY RUNNER_ENVIRONMENT
mkdir observations
export COMPOSER_DISABLE_NETWORK=1 CARGO_NET_OFFLINE=true
export OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1
export SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
export SURFACE_INSTALL_DIR="$RUNNER_TEMP/Surface SDK Ω"
kit="$PWD/candidate/release"
sh "$kit/install.sh" --from "$kit"
export SURFACE_SDK="$SURFACE_INSTALL_DIR/surface"
"$SURFACE_SDK" --version
php -r '
    require "scripts/cli.php";
    writeJson("observations/input.json", [
        "suite" => $argv[1], "sha" => $argv[2],
        "sdk" => hash_file("sha256", $argv[3] . "/surface-sdk-linux-x64.zip"),
        "catalog" => hash_file("sha256", $argv[3] . "/catalog/catalog.json"),
        "test" => hash_file("sha256", "tests/ci-installed.sh"),
    ]);
' "$suite" "$GITHUB_SHA" "$kit"
if [[ "$suite" != desktop && "$suite" != android ]]; then
    export SURFACE_TEST_XVFB=/usr/bin/Xvfb
    if [[ "$suite" == web || "$suite" == frameworks ]]; then
        # Check the actual sandbox from the same unprivileged namespace as
        # the apps. An unavailable browser must not look like an OCR timeout.
        bwrap --ro-bind / / --die-with-parent true
        for library in libwebkit2gtk-4.1.so.0 libwebkitgtk-6.0.so.4; do
            # The GTK 3 and GTK 4 libraries cannot share a process.
            php -d ffi.enable=1 -r 'FFI::cdef("unsigned int webkit_get_major_version(void);", $argv[1]); echo "Loaded $argv[1]\n";' "$library"
        done
    fi
    opts=(--platform linux --report "$PWD/observations/profiles")
    if [[ "$suite" == plugins ]]; then
        export SURFACE_TEST_GLIB="$RUNNER_TEMP/glib/usr"
    fi
    if [[ "$suite" == apks || "$suite" == android-* ]]; then
        export ANDROID_SDK_ROOT="$ANDROID_HOME"
        if [[ "$suite" == apks ]]; then
            opts+=(--platform android --platform ios)
        else
            [[ -c /dev/kvm && -r /dev/kvm && -w /dev/kvm ]] || exit 1
            export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" SURFACE_ANDROID_EPHEMERAL=1
            export SURFACE_ANDROID_BOOT_TIMEOUT=480 SURFACE_ANDROID_RAM_MB=1536
            opts=(--platform android --report "$PWD/observations/profiles" --profiles-only --profile "${suite#android-}")
        fi
        if [[ "$suite" == apks || "$suite" == android-plugins ]]; then
            # Standard Go has its own locked set, independent of the SDK catalog.
            mapfile -t packages < <(jq -r '.require | keys[] | select(startswith("surfacephp/")) | split("/")[1]' apps/surface-go/composer.json)
            [[ ${#packages[@]} == 33 ]] || exit 1
            for package in "${packages[@]}"; do
                opts+=(--package "$package")
            done
        fi
    else
        opts+=(--profiles-only --profile "$suite")
    fi
    if [[ "$suite" == *frameworks ]]; then
        opts+=(--web-fixtures "$RUNNER_TEMP/frameworks")
    fi
    exec php tests/acceptance.php "$kit" "${opts[@]}"
fi
status=0
if [[ "$suite" == desktop ]]; then
    export SURFACE_TEST_XVFB=/usr/bin/Xvfb
    export SURFACE_PLAYWRIGHT="$RUNNER_TEMP/browser/node_modules/playwright"
    SURFACE_CHROMIUM="$(command -v google-chrome)"
    SURFACE_TEST_MAGICK="$(command -v magick)"
    export SURFACE_CHROMIUM SURFACE_TEST_MAGICK
    php tests/linux-idle.php "$PWD/observations/idle" || status=1
    SURFACE_TEST_STUDIO_DEB=1 php tests/studio-browser.php "$PWD/observations/studio" "$kit/start-studio.sh" || status=1
    php tests/dev-client.php "$SURFACE_INSTALL_DIR" || status=1
    php tests/local-plugins.php "$SURFACE_SDK" || status=1
    php tests/local-version-guard.php "$SURFACE_SDK" || status=1
    env "${identity[@]}" php tests/local-release.php "$kit" || status=1
    php tests/catalog-baseline.php "$SURFACE_SDK" "$kit" || status=1
    php tests/acceptance.php "$kit" --platform linux --profile cli --profile pairing \
        --profiles-only --report "$PWD/observations/profiles" || status=1
else
    export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" ANDROID_SDK_ROOT="$ANDROID_HOME"
    export SURFACE_ANDROID_BOOT_TIMEOUT=480 SURFACE_ANDROID_RAM_MB=1536
    export SURFACE_ANDROID_EPHEMERAL=1
    apps="$PWD/candidate/android"
    php tests/acceptance.php "$kit" --platform android --profile jvm --profiles-only \
        --android-json "$RUNNER_TEMP/android-json.jar" --report "$PWD/observations/profiles" || status=1
    [[ -c /dev/kvm && -r /dev/kvm && -w /dev/kvm ]] ||
        { echo 'No KVM access for the isolated runner' >&2; exit 1; }
    php tests/android-pairing-suite.php "$SURFACE_SDK" "$apps" "$PWD/observations/pairing" \
        --device-report "$PWD/observations/device" || status=1
fi
exit "$status"
