#!/usr/bin/env bash
# Exercise only the public kit copied from the Linux job. Nothing in the
# extracted artifact (including the installer) runs with runner privileges.
set -euo pipefail
suite="${1:?Supply desktop or android}"
[[ "$suite" == desktop || "$suite" == android ]] || exit 2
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
status=0
if [[ "$suite" == desktop ]]; then
    export SURFACE_TEST_XVFB=/usr/bin/Xvfb
    export SURFACE_PLAYWRIGHT="$RUNNER_TEMP/browser/node_modules/playwright"
    SURFACE_CHROMIUM="$(command -v google-chrome)"
    SURFACE_TEST_MAGICK="$(command -v magick)"
    export SURFACE_CHROMIUM SURFACE_TEST_MAGICK
    php tests/linux-idle.php "$PWD/observations/idle" || status=1
    php tests/studio-browser.php "$PWD/observations/studio" "$kit/start-studio.sh" || status=1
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
    SURFACE_ANDROID_TEST_WORK="$RUNNER_TEMP/device-avd" bash tests/run-android-emulator.sh suite \
        python3 tests/android-native-suite.py "$apps" "$PWD/observations/device" --case device || status=1
    python3 tests/android-pairing.py "$SURFACE_SDK" "$apps" "$PWD/observations/pairing" || status=1
fi
exit "$status"
