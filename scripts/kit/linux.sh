#!/usr/bin/env bash
set -euo pipefail
if [[ $# == 0 ]]; then
    [[ "$UID" != 0 && "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface &&
       -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" && "$KIT_NAME" == SurfacePHP-*-linux-x64 ]]
    exec sudo -n /usr/bin/unshare --net /bin/bash -euc '
        /usr/sbin/ip link set lo up
        exec /usr/bin/setpriv --reuid="$1" --regid="$2" --init-groups --bounding-set=-all \
            --inh-caps=-all --ambient-caps=-all --no-new-privs -- /usr/bin/env -i "${@:3}"
    ' isolated "$UID" "$(id -g)" "HOME=$RUNNER_TEMP/rehearsal/home" "PATH=$PATH" "LANG=C.UTF-8" \
        "ANDROID_HOME=$ANDROID_HOME" "JAVA_HOME=$JAVA_HOME" "RUNNER_TEMP=$RUNNER_TEMP" \
        "CARGO_HOME=${CARGO_HOME:-$HOME/.cargo}" "RUSTUP_HOME=${RUSTUP_HOME:-$HOME/.rustup}" \
        "COMPOSER_DISABLE_NETWORK=1" "CARGO_NET_OFFLINE=true" "OMP_THREAD_LIMIT=1" "MAGICK_THREAD_LIMIT=1" \
        "KIT_NAME=$KIT_NAME" "KIT_VERSION=$KIT_VERSION" "SURFACE_TEST_XVFB=/usr/bin/Xvfb" \
        /bin/bash "$0" "$(readlink /proc/self/ns/net)"
fi
[[ $# == 1 && "$UID" != 0 && "$(readlink /proc/self/ns/net)" != "$1" && "$(ip -o link show | cut -d: -f2)" == " lo" &&
    -z "$(ip route show)" && "$HOME" == "$RUNNER_TEMP/rehearsal/home" ]]
grep -Eq '^CapBnd:[[:space:]]+0+$' /proc/self/status
grep -Eq '^NoNewPrivs:[[:space:]]+1$' /proc/self/status
umask 077
mkdir "$HOME"
out="$RUNNER_TEMP/rehearsal"
tests="$PWD/tests"
scripts="$PWD/scripts/kit"
kit="$out/clean/$KIT_NAME"
cd "$kit"
sha256sum --quiet -c SHA256SUMS
echo 'Checking documented default, selected and combined installations'
sh verify.sh
selected="$out/Selected packages"
SURFACE_VERIFY_REPORT="$selected" sh verify.sh --package files --package clipboard
jq -e '.counts == {"PASS":12} and .projects == {"empty":[], "clipboard":["clipboard"], "files":["files"],
  "combined":["clipboard","files"]} and .tests["linux/combined"].status == "PASS"' "$selected/results.json"
digest="$(sha256sum "$selected/results.json")"
ln -s "$kit" "$out/alias"
ln -s "$out/missing" "$out/dangling"
for invalid in "$selected" relative "$kit/report" "$out/alias/report" "$out/dangling" "$out/other/../unsafe"; do
    rc=0
    SURFACE_VERIFY_REPORT="$invalid" sh verify.sh || rc=$?
    [[ "$rc" == 2 && "$(sha256sum "$selected/results.json")" == "$digest" ]]
done
[[ ! -e "$kit/report" && ! -e "$out/missing" && ! -e "$out/unsafe" && ! -e "$out/other" ]]
echo 'PASS retained report: 12 checks, six unsafe destinations rejected'
sh verify.sh --combined-only
echo 'Checking the six Device scenarios'
php checks/acceptance.php . --platform linux --package device --report "$out/device"
jq -e '.counts=={"PASS":6} and .tests["linux/device"].status=="PASS"' "$out/device/results.json"
sh start-studio.sh --install-only
read -r version digest < install-linux-x64.txt
cli="$HOME/SurfacePHP-$version/sdk/surface"
[[ "$version" == "$KIT_VERSION" && "$("$cli" --version)" == "SurfacePHP $version" ]]
"$cli" check examples/nsh-shortcut | grep -F 'Unassigned'
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
"$cli" new "$work/App"
cd "$work/App"
"$cli" plugin add device
cp "$kit/examples/device/app.php" app.php
"$cli" check
SURFACE_ANDROID_APP_ID=dev.example.device SURFACE_ANDROID_LABEL=Device \
    "$cli" build . "$work/device.apk" --platform android
unzip -tq "$work/device.apk"
sha256sum "$work/device.apk"
cd "$kit"
export SURFACE_SDK="$cli" SURFACE_PLAYWRIGHT="$RUNNER_TEMP/browser/node_modules/playwright"
SURFACE_CHROMIUM="$(command -v google-chrome)"
SURFACE_TEST_MAGICK="$(command -v magick)"
export SURFACE_CHROMIUM SURFACE_TEST_MAGICK SURFACE_TEST_STUDIO_DEB=1
status=0
php "$tests/studio-browser.php" "$out/studio" "$kit/start-studio.sh" || status=1
php "$scripts/shortcut.php" "$out/shortcut" || status=1
php "$scripts/links.php" "$out/links" || status=1
if (( status )); then
    for log in "$out/shortcut/app.log" "$out/links"/host-*.log; do
        if [[ -f "$log" ]]; then
            grep -E 'PHP (Warning|Fatal error)|^surface: |Gtk-WARNING|Gdk-WARNING' "$log" | head -c 2048 || true
        fi
    done
fi
sha256sum --quiet -c SHA256SUMS
[[ $status == 0 ]]
echo 'PASS Linux clean kit, Android APK, Studio ZIP and DEB'
