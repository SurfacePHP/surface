#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
stage="$(mktemp -d "${TMPDIR:-/tmp}/web-fixture.XXXXXXXX")"
trap 'rm -rf "$stage"' EXIT
framework="${1:-symfony}"
fixtures="${SURFACE_WEB_FIXTURES:-$PWD/.surface/web-framework-fixtures}"
project="$stage/$framework"
case "$framework" in
    webplain)
        cp -R tests/fixtures/web "$project"
        ;;
    symfony)
        mkdir -p "$project"/var/{cache,log,sessions}
        template=templates/welcome.html.twig
        ;;
    laravel)
        export SURFACE_ANDROID_WEB_ALLOW_EVAL=1
        mkdir -p "$project"/{bootstrap/cache,storage/framework/{views,sessions,cache},storage/logs}
        template=resources/views/welcome.blade.php
        ;;
    *) exit 2 ;;
esac
if [[ "$framework" != webplain ]]; then
    cp -R "tests/web-frameworks/$framework/." "$project/"
    cp -R "$fixtures/$framework/vendor" "$project/"
    if [[ $framework == symfony ]]; then
        cp "$fixtures"/symfony/public/{stimulus,live}.js "$project/public/"
    fi
    cp tests/web-frameworks/upload.js "$project/public/"
    cp tests/web-frameworks/report.php "$project/"
    sed -i 's|</body>|<script src="/upload.js"></script></body>|' "$project/$template"
fi
export SURFACE_ANDROID_APP_ID="dev.surfacephp.$framework" SURFACE_ANDROID_LABEL="$framework"
if [[ -n "${SURFACE_SDK:-}" ]]; then
    "$SURFACE_SDK" wrap "$project" --prepare
    "$SURFACE_SDK" build "$project" "$stage/web.apk" --platform android
else
    bash platform/android/web/build-apk.sh "$project" "$stage/web.apk" x86_64
fi
if [[ -n "${2:-}" ]]; then
    [[ ! -e "$2" && ! -L "$2" ]] || { echo 'Choose a new APK output path' >&2; exit 1; }
    mv "$stage/web.apk" "$2"
    exit 0
fi
SURFACE_ANDROID_EPHEMERAL=1 bash tests/run-android-emulator.sh web-app "$stage/web.apk" "$framework"
