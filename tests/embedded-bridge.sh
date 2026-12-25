#!/usr/bin/env bash
# Constant function names exercise PHP 8.5's special function-call optimizer.
set -euo pipefail
cli="$(realpath "${1:?Pass the installed SDK launcher}")"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export HOME="$work/home" XDG_CACHE_HOME="$work/cache"
mkdir -p "$HOME" "$work/project"
cat > "$work/project/app.php" <<'PHP'
<?php
declare(strict_types=1);
require getenv('SURFACE_AUTOLOAD');
if (!function_exists('surface_native_call') || !is_callable('surface_native_call')) {
    throw new RuntimeException('Missing native host function');
}
$owner = (new ReflectionFunction('surface_native_call'))->getExtensionName();
if ($owner !== 'surface_host' || !extension_loaded('surface_host')) {
    throw new RuntimeException('Missing native host module');
}
for ($i = 0; $i < 2; ++$i) {
    $response = json_decode(surface_native_call('missing_api_probe', 'ping', '{}'), true, flags: JSON_THROW_ON_ERROR);
    if ($response['ok'] !== false || !is_string($response['error']) || $response['error'] === '') {
        throw new RuntimeException('Expected a missing plugin diagnostic');
    }
}
Surface\App::run(new Surface\Text('owner', 'Bridge loaded: '.$owner));
PHP
# Newly written files skip optimization during OPcache's update protection period.
touch -t 202001010000 "$work/project/app.php"
"$cli" check "$work/project" | grep -F 'Bridge loaded: surface_host'
"$cli" build "$work/project" "$work/app"
touch -t 202001010000 "$work/app/app/app.php"
mv "$work/project" "$work/moved"
"$work/app/surface" --check | grep -F 'Bridge loaded: surface_host'
echo "Embedded host module, reflection and repeated API calls passed"
