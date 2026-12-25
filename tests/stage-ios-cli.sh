#!/usr/bin/env bash
# Mirror build-sdk.sh's runtime layout for the standalone iOS simulator job.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
sdk="${1:?Pass a fresh iOS CLI directory}"
mkdir -- "$sdk"
sdk="$(cd -- "$sdk" && pwd -P)"
cd "$root"
contents="$sdk/Surface.app/Contents"
runtime="$contents/Resources/sdk"
mkdir -p "$contents/MacOS" "$runtime"
ln -s "$(command -v php)" "$contents/MacOS/php"
cp scripts/{mobile,plugins,cli}.php "$sdk/"
install -m755 platform/macos/surface.sh "$sdk/surface"
php scripts/stage-php-sdk.php "$root" "$runtime"
bash platform/macos/stage-ios.sh "$sdk"
php -r '
    $sdk = $argv[1];
    require $sdk . "/autoload.php";
    if (!is_file($sdk . "/vendor/composer/autoload_real.php") ||
        !class_exists(Surface\App::class) || !class_exists(GuzzleHttp\Client::class)) {
        throw new RuntimeException("iOS SDK runtime dependencies are incomplete");
    }
' "$runtime"
"$sdk/surface" check "$root/tests/runtime/apple" --platform ios
