#!/usr/bin/env bash
set -euo pipefail
here=$(cd -- "$(dirname -- "$0")" && pwd)
root=$(cd -- "$here/../.." && pwd)
fixtures="${SURFACE_WEB_FIXTURES:-$root/.surface/web-framework-fixtures}"
php=${PHP_BIN:-$root/.surface/runtime/bin/php}
composer=${COMPOSER_BIN:-$(command -v composer)}
mkdir -p "$fixtures"
for framework in laravel symfony; do
    destination="$fixtures/$framework"
    mkdir -p "$destination"
    cp -R "$here/$framework/." "$destination/"
    cp "$here/report.php" "$destination/"
    if [[ $framework == laravel ]]; then
        mkdir -p "$destination"/{bootstrap/cache,storage/framework/{views,sessions,cache},storage/logs}
        rm -f "$destination"/bootstrap/cache/{packages,services}.php
    fi
    "$php" "$composer" --working-dir="$destination" install --no-interaction --prefer-dist --no-progress --no-scripts --no-plugins
    if [[ $framework == symfony ]]; then
        npm install --prefix "$fixtures/assets" --no-audit --no-fund --ignore-scripts @hotwired/stimulus@3.2.2
        cp "$fixtures/assets/node_modules/@hotwired/stimulus/dist/stimulus.js" "$destination/public/stimulus.js"
        cp "$destination/vendor/symfony/ux-live-component/assets/dist/live_controller.js" "$destination/public/live.js"
    fi
done
