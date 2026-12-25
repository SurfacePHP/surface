#!/usr/bin/env bash
# Exercise the macOS PHP feature set with the host compiler. No Darwin ABI,
# code signing or framework behavior is inferred from this test.
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)"
work="${1:?Specify a new build directory}"
catalog="$(cd "${2:?Specify a catalog directory}" && pwd -P)"
[[ ! -e "$work" && ! -L "$work" && "$work" != *[[:space:]]* ]] || exit 2
: "${PHP_SOURCE_ARCHIVE:?Supply the PHP 8.5.12 archive}"
: "${SURFACE_COMPOSER_PHAR:?Supply Composer 2.11.3}"
printf '%s  %s\n' 08bc2eba2a588654ade1357174aa646b761556c862dda0678345ee29ed481209 \
    "$PHP_SOURCE_ARCHIVE" | shasum -a 256 -c -
printf '%s  %s\n' 04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec \
    "$SURFACE_COMPOSER_PHAR" | shasum -a 256 -c -
mkdir "$work"
work="$(cd "$work" && pwd -P)"
export HOME="$work/home" COMPOSER_DISABLE_NETWORK=1 TMPDIR="$work/tmp"
mkdir "$HOME" "$work/source" "$TMPDIR"
source "$root/platform/macos/php-profile.sh"
bash "$root/platform/macos/build-php-libs.sh" "$work/deps"
surface_php_profile "$work/deps"
tar -xf "$PHP_SOURCE_ARCHIVE" -C "$work/source" --strip-components=1
(
    cd "$work/source"
    ./configure --prefix="$work/prefix" "${php_features[@]}" --with-iconv
    make -j"${JOBS:-2}"
    make install
)
exec bash "$root/tests/php-apple-check.sh" "$work" "$catalog"
