#!/usr/bin/env bash
set -euo pipefail
[[ "$RUNNER_ENVIRONMENT" == github-hosted && "$GITHUB_REPOSITORY" == SurfacePHP/surface &&
   -z "${GH_TOKEN:-}${GITHUB_TOKEN:-}" && "$KIT_NAME" == SurfacePHP-*-macos-arm64 ]]
[[ "$(uname -sm)" == "Darwin arm64" && "$UID" != 0 ]]
umask 077
out="$RUNNER_TEMP/rehearsal"
kit="$out/clean/$KIT_NAME"
reports="$out/apple"
work="$out/Projects Ω"
mkdir "$reports" "$work" "$out/home"
runner_home="$HOME"
export HOME="$out/home"
export COMPOSER_DISABLE_NETWORK=1 COMPOSER_HOME="$work/composer"
cd "$kit"
shasum -a 256 -c SHA256SUMS > "$out/before.txt"
read -r version digest < install-macos-arm64.txt
[[ "$version" == "$KIT_VERSION" ]]
base="$HOME/SurfacePHP-$version"
echo "$digest  surface-sdk-macos-arm64.zip" | shasum -a 256 -c -
SURFACE_INSTALL_DIR="$base/sdk" sh install.sh --from "$PWD"
cli="$base/sdk/surface"
[[ "$("$cli" --version)" == "SurfacePHP $version" ]]
"$cli" plugin list > "$out/plugins.txt"
[[ "$(grep -c '^surfacephp/' "$out/plugins.txt")" == 85 ]]
"$cli" check examples/nsh-shortcut | grep -F 'Unassigned'
"$cli" new "$work/App"
"$cli" check "$work/App" | grep -F 'Count: 2'
"$cli" build "$work/App" "$work/Counter.app"
codesign --verify --deep --strict "$work/Counter.app"
(
    cd "$work/App"
    "$cli" plugin add device
    cat > app.php <<'PHP'
<?php
require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
$answer = Surface\Device\Device::info();
Surface\App::run(new Surface\Text('system', 'Device: ' . $answer['platform']));
PHP
    "$cli" check | grep -F 'Device: macos'
    "$cli" build . "$work/Device.app"
)
codesign --verify --deep --strict "$work/Device.app"
# Use the disposable runner's own CoreSimulator service for the Xcode probes.
export HOME="$runner_home"
php checks/macos-probes.php --check-sources --report "$reports/sources.json"
php checks/macos-probes.php --report "$reports/mac.json"
php checks/ios-probes.php --report "$reports/simulator.json"
jq -e -s --arg pin "$KIT_CATALOG" '
  all(.[]; .status == "PASS" and .source.sha256 == $pin)
  and .[0].level == "analysis" and .[0].source.packages == .[1].source.packages
  and .[1].level == "runtime/ABI" and (.[1].cases | length == 11)
  and all(.[1].cases[]; .status == "PASS" and (.observations.abi | startswith("PASS ")))
  and .[2].level == "emulator" and (.[2].source.packages | length == 10)
  and .[2].created != null and .[2].deleted == .[2].created
  and .[2].stages == {"grant":"PASS","revoke":"PASS","grant-again":"PASS"}
' "$reports/sources.json" "$reports/mac.json" "$reports/simulator.json"
shasum -a 256 -c SHA256SUMS > "$out/after.txt"
cmp "$out/before.txt" "$out/after.txt"
cd "$out"
export HOME="$out/home"
mv "$work/App" "$work/App-moved"
mv "$base/sdk" "$base/sdk-moved"
mv "$kit" "$kit-moved"
"$work/Counter.app/Contents/MacOS/surface" --check | grep -F 'Count: 2'
"$work/Device.app/Contents/MacOS/surface" --check | grep -F 'Device: macos'
mv "$kit-moved" "$kit"
echo 'PASS macOS clean kit, 85 packages, two standalone exports, macOS and iOS probes'
