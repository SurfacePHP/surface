#!/usr/bin/env bash
set -euo pipefail
sdk="$(cd -- "$(dirname -- "$1")" && pwd)/$(basename -- "$1")"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT

"$sdk" --version
"$sdk" --nsh-api | php -r '
$api = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$names = array_column($api["components"], "name");
if ($api["protocol"] != ["snapshot"=>1, "pluginAbi"=>1, "preview"=>1, "web"=>1]
    || array_diff(["NavStack", "NavPage", "Dialog", "List"], $names)
    || array_intersect(["Stack", "Screen", "Modal", "VirtualList"], $names)) exit(1);'
# The SDK must be usable without an external interpreter on PATH.
mkdir "$work/sdk-path"
for tool in bash dirname basename mkdir cp ls; do
    ln -s "$(command -v "$tool")" "$work/sdk-path/$tool"
done
PATH="$work/sdk-path" "$sdk" init --native "$work/explicit-native"
[[ -f "$work/explicit-native/app.php" ]]
mkdir "$work/explicit-web"
printf '<?php echo "Hello web";\n' > "$work/explicit-web/index.php"
PATH="$work/sdk-path" "$sdk" init --web "$work/explicit-web" </dev/null
[[ -f "$work/explicit-web/surface.web.json" ]]
"$sdk" new "$work/project"
mkdir "$work/parse error"
printf '<?php\nsyntax error here;\n' > "$work/parse error/app.php"
if "$sdk" check "$work/parse error" >"$work/parse.log" 2>&1; then
    echo "A syntax error should fail the project check" >&2
    exit 1
fi
grep -iF 'syntax error' "$work/parse.log"
grep -E 'app\.php(:| on line )2\b' "$work/parse.log"
touch "$work/project/.env"
if "$sdk" new "$work/project"; then
    echo "Existing project should not be overwritten" >&2
    exit 1
fi
cat >> "$work/project/app.php" <<'PHP'

$file = __DIR__ . '/window.json';
$expected = is_file($file) ? '{"title":"Notes"}' : false;
if (getenv('SURFACE_WINDOW_ATTRIBUTES') !== $expected) {
    throw new RuntimeException('Incorrect window attributes');
}
PHP
SURFACE_WINDOW_ATTRIBUTES=stale "$sdk" check "$work/project" | grep -F 'Count: 2'
window="$work/project/window.json"
for invalid in '{"minSzie":{}}' '\xff'; do
    printf '%b' "$invalid" > "$window"
    if "$sdk" check "$work/project" 2>"$work/error"; then
        echo "Invalid window.json should prevent startup" >&2
        exit 1
    fi
    grep -F 'window.json:' "$work/error"
done
printf '\xef\xbb\xbf%s' '{"title":"Notes"}' > "$window"
"$sdk" check "$work/project" | grep -F 'Count: 2'
"$sdk" build "$work/project" "$work/bundle"
[[ -f "$work/bundle/lib/libphp.so" && ! -e "$work/bundle/surface-watch" ]]
if [[ -f "$(dirname "$sdk")/web-cli-only" ]]; then
    "$sdk" build "$work/explicit-web" "$work/web-export"
    [[ -x "$work/web-export/php.bin" && -x "$work/web-export/surface-web.bin" ]]
    [[ ! -e "$work/web-export/lib/libphp.so" && ! -e "$work/web-export/surface.bin" ]]
    "$work/web-export/surface" --check
fi
cmp "$window" "$work/bundle/app/window.json"
grep -Eq '^dev\.surfacephp\.[a-z][a-z0-9]*$' "$work/bundle/app-id"
php -r '
$id = trim(file_get_contents("$argv[1]/app-id"));
$info = json_decode(file_get_contents("$argv[1]/app-info.json"), true, flags: JSON_THROW_ON_ERROR);
if ($info !== ["id"=>$id, "name"=>"project", "version"=>"0.1.0", "build"=>1, "development"=>true]) {
    throw new RuntimeException("Wrong default app metadata");
}' "$work/bundle"
if [[ "${SURFACE_TEST_CORE:-0}" == 1 ]]; then
    LD_LIBRARY_PATH="$work/bundle/lib" php "$(dirname "$0")/native-features.php" "$work/bundle/surface.bin"
    [[ -z "$(find "$work/bundle/lib" -name 'libsurface_plugin_*.so' -print -quit)" ]]
fi
[[ ! -e "$work/bundle/app/.env" ]]
"$work/bundle/surface" --check | grep -F 'Count: 2'
if [[ -x "$(dirname "$sdk")/surface-native.bin" ]]; then
    "$sdk" build "$work/project" "$work/lean" --without-webview
    "$work/lean/surface" --check | grep -F 'Count: 2'
    [[ -f "$work/lean/without-webview" && ! -e "$work/bundle/without-webview" ]]
    # NSH 0.10 opens WebKitGTK via dlopen only when a WebView is created.
    for runner in "$work/lean/surface.bin" "$work/bundle/surface.bin"; do
        deps="$(readelf -d "$runner")"
        [[ "$deps" != *libwebkitgtk* && "$deps" != *libjavascriptcoregtk* ]]
    done
    LC_ALL=C grep -aFq 'libwebkitgtk-6.0.so.4' "$work/bundle/surface.bin"
    if LC_ALL=C grep -aFq 'libwebkitgtk-6.0.so.4' "$work/lean/surface.bin"; then
        echo "WebKit loader present in --without-webview build" >&2
        exit 1
    fi
    "$sdk" build "$work/project" "$work/cpu" --disable-gpu
    [[ -f "$work/cpu/disable-gpu" && ! -e "$work/cpu/without-webview" ]]
    [[ ! -e "$work/bundle/disable-gpu" && ! -e "$work/lean/disable-gpu" ]]
    cmp "$work/bundle/surface.bin" "$work/cpu/surface.bin"
    if "$sdk" build "$work/explicit-web" "$work/unsupported" --without-webview; then
        echo "Web builds must not accept --without-webview" >&2
        exit 1
    fi
fi
# The application launcher only needs shell utilities, not language toolchains.
mkdir "$work/minimal-path"
ln -s "$(command -v bash)" "$work/minimal-path/bash"
ln -s "$(command -v dirname)" "$work/minimal-path/dirname"
PATH="$work/minimal-path" "$work/bundle/surface" --check | grep -F 'Count: 2'
if "$sdk" build "$work/project" "$work/bundle"; then
    echo "Existing bundle should not be overwritten" >&2
    exit 1
fi
echo "CLI smoke tests passed"
