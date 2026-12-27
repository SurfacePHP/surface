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
        /bin/bash "$0" "$suite" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 2 && "$UID" -ne 0 && "$(readlink /proc/self/ns/net)" != "$2" &&
   "$(ip -o link show | cut -d: -f2)" == ' lo' && "$(ip route show)" == '' ]] ||
   { echo 'Expected an isolated, unprivileged loopback namespace' >&2; exit 1; }
umask 077
mkdir observations
export COMPOSER_DISABLE_NETWORK=1 CARGO_NET_OFFLINE=true
export PYTHONDONTWRITEBYTECODE=1 OMP_THREAD_LIMIT=1 MAGICK_THREAD_LIMIT=1
export SURFACE_TEST_LOOPBACK_NS="$(readlink /proc/self/ns/net)"
export SURFACE_INSTALL_DIR="$RUNNER_TEMP/Surface SDK Ω"
kit="$PWD/candidate/release"
sh "$kit/install.sh" --from "$kit"
export SURFACE_SDK="$SURFACE_INSTALL_DIR/surface"
"$SURFACE_SDK" --version
python3 - "$suite" "$GITHUB_SHA" "$kit" <<'PY'
import hashlib, json, pathlib, sys
kit = pathlib.Path(sys.argv[3])
def sha(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()
receipt = dict(suite=sys.argv[1], sha=sys.argv[2], sdk=sha(kit / "surface-sdk-linux-x64.zip"),
               catalog=sha(kit / "catalog/catalog.json"), test=sha(pathlib.Path("tests/ci-installed.sh")))
pathlib.Path("observations/input.json").write_text(json.dumps(receipt, indent=2) + "\n")
PY
if [[ "$suite" != desktop && "$suite" != android ]]; then
    export SURFACE_TEST_XVFB=/usr/bin/Xvfb
    if [[ "$suite" == web || "$suite" == frameworks ]]; then
        # Check the actual sandbox from the same unprivileged namespace as
        # the apps. An unavailable browser must not look like an OCR timeout.
        bwrap --ro-bind / / --die-with-parent true
        for library in libwebkit2gtk-4.1.so.0 libwebkitgtk-6.0.so.4; do
            # The GTK 3 and GTK 4 libraries cannot share a process.
            /usr/bin/python3 -c 'import ctypes, sys; ctypes.CDLL(sys.argv[1]); print("Loaded", sys.argv[1])' "$library"
        done
    fi
    opts=(--platform linux --report "$PWD/observations/profiles")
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
            # Standard Go package set. AdMob needs a separate custom Gradle build.
            mapfile -t packages < <(jq -r '.plugins | del(.admob) | keys[]' scripts/component-versions.json)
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
    # Use the distro interpreter so D-Bus and GLib bindings match the host.
    exec /usr/bin/python3 -B tests/acceptance.py "$kit" "${opts[@]}"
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
    python3 tests/acceptance.py "$kit" --platform linux --profile cli --profile pairing \
        --profiles-only --report "$PWD/observations/profiles" || status=1
else
    export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" ANDROID_SDK_ROOT="$ANDROID_HOME"
    export SURFACE_ANDROID_BOOT_TIMEOUT=480 SURFACE_ANDROID_RAM_MB=1536
    export SURFACE_ANDROID_EPHEMERAL=1
    apps="$PWD/candidate/android"
    python3 tests/acceptance.py "$kit" --platform android --profile jvm --profiles-only \
        --android-json "$RUNNER_TEMP/android-json.jar" --report "$PWD/observations/profiles" || status=1
    [[ -c /dev/kvm && -r /dev/kvm && -w /dev/kvm ]] ||
        { echo 'No KVM access for the isolated runner' >&2; exit 1; }
    python3 tests/android-pairing.py "$SURFACE_SDK" "$apps" "$PWD/observations/pairing" \
        --device-report "$PWD/observations/device" || status=1
fi
exit "$status"
