#!/usr/bin/env bash
# Test the real project stagers without compiling platform runners.
set -euo pipefail
root="$(cd -- "$(dirname -- "$0")/.." && pwd -P)"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
sdk="$work/SDK with spaces"
project="$work/Example Ω"
mkdir -p "$sdk"/{android,sdk/src,sdk/vendor/composer,lib} "$project"/{nested,public/build,vendor/example/code}
cp "$root/scripts/"{cli.php,plugins.php,project.php,app-launcher.sh} "$sdk/"
install -m755 "$root/scripts/surface-cli.sh" "$sdk/surface"
ln -s "$(command -v php)" "$sdk/php.bin"
cp "$root/platform/android/prepare-app.php" "$sdk/android/"
touch "$sdk"/{surface-core.bin,surface-web.bin,sdk/autoload.php,sdk/vendor/composer/autoload_real.php}
printf '%s\n' '<?php' > "$project/app.php"
cp "$project/app.php" "$project/public/index.php"
echo 'asset' > "$project/public/build/app.js"
echo 'code' > "$project/vendor/example/code/class.php"
markers=(.env .env.local nested/.env.production nested/auth.json nested/.npmrc
    nested/.git/config nested/.surface/private.txt nested/id_ed25519 nested/id_rsa
    nested/cert.pem nested/private.KEY nested/private.p8 nested/upload.jks
    nested/debug.keystore nested/identity.p12 nested/profile.mobileprovision
    nested/google-services.json nested/GoogleService-Info.plist
    nested/node_modules/local.txt nested/target/release/binary
    bootstrap/cache/config.php var/cache/prod/data var/log/app.log
    storage/logs/app.log storage/framework/sessions/id config/secrets/prod/vault
    storage/services.json storage/android-pair.txt storage/ios-qr.png storage/token.tmp)
for name in "${markers[@]}"; do
    mkdir -p "$project/$(dirname -- "$name")"
    echo 'fixture-only' > "$project/$name"
done
verify() {
    local data="$1" name
    for name in "${markers[@]}"; do
        if [[ -e "$data/$name" ]]; then
            echo "Local file included in $data: $name" >&2
            exit 1
        fi
    done
    for name in app.php public/index.php public/build/app.js vendor/example/code/class.php; do
        cmp "$project/$name" "$data/$name"
    done
}
echo '{"name":"Unrelated data"}' > "$project/app-info.json"
SURFACE_APP_ID=dev.test.desktop SURFACE_APP_LABEL='Probe Ω' SURFACE_APP_BUILD=42 SURFACE_APP_VERSION=1.2.3 \
    "$sdk/surface" build "$project" "$work/native"
verify "$work/native/app"
cmp "$project/app-info.json" "$work/native/app/app-info.json"
php -r '
$info = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if ($info !== ["id"=>"dev.test.desktop", "name"=>"Probe Ω", "version"=>"1.2.3", "build"=>42, "development"=>true]) {
    throw new RuntimeException("Incorrect desktop App.info");
}' "$work/native/app-info.json"
for number in 0 -1 01 1.5 9223372036854775808; do
    if SURFACE_APP_BUILD="$number" "$sdk/surface" build "$project" "$work/invalid" >"$work/log" 2>&1; then
        echo "Accepted invalid build number: $number" >&2
        exit 1
    fi
    grep -F 'SURFACE_APP_BUILD' "$work/log"
    [[ ! -e "$work/invalid" ]]
done
mkdir -p "$work/mobile/assets/surface-app/app"
SURFACE_ANDROID_UNSIGNED=1 SURFACE_ANDROID_LABEL="Probe Ω" SURFACE_ANDROID_APP_ID=dev.test.example \
    SURFACE_ANDROID_VERSION_NAME=2.3.1 SURFACE_ANDROID_VERSION_CODE=71 \
    php "$sdk/android/prepare-app.php" "$sdk/sdk" "$work/mobile" "$project" "$root/platform/android/AndroidManifest.xml"
php -r '
$info = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
if ($info !== ["id"=>"dev.test.example", "name"=>"Probe Ω", "version"=>"2.3.1", "build"=>71, "development"=>false]) {
    throw new RuntimeException("Incorrect Android release App.info");
}' "$work/mobile/assets/surface-app/app/app-info.json"
verify "$work/mobile/assets/surface-app/app/project"
echo '{"mode":"web","public":"public","entry":"index.php"}' > "$project/surface.web.json"
"$sdk/surface" build "$project" "$work/web"
verify "$work/web/app"
[[ ! -e "$work/web/app-info.json" ]]
mkdir -p "$work/android-web/assets"
php "$root/platform/android/web/stage-project.php" "$project" "$work/example.apk" "$work/android-web" dev.example.test Example
unzip -q "$work/android-web/assets/project.zip" -d "$work/extracted"
verify "$work/extracted"
echo '{"mode":"hybrid","public":"public","entry":"index.php"}' > "$project/surface.web.json"
"$sdk/surface" build "$project" "$work/hybrid"
verify "$work/hybrid/app"
[[ ! -e "$work/hybrid/app-info.json" ]]
cmp "$project/app-info.json" "$work/hybrid/app/app-info.json"
ln -s "$work/elsewhere" "$project/outside"
if "$sdk/surface" build "$project" "$work/unsafe"; then
    echo "Accepted a link outside the project" >&2
    exit 1
fi
[[ ! -e "$work/unsafe" ]]
echo 'Native and Web project staging excludes local state and preserves application assets'
