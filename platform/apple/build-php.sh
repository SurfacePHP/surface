#!/usr/bin/env bash
set -euo pipefail

root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)"
source "$root/platform/apple/target.sh"
version=8.5.12
archive="${PHP_SOURCE_ARCHIVE:-$root/.surface/php-$version/php.tar.xz}"
[[ -f "$archive" ]] || { echo "Set PHP_SOURCE_ARCHIVE to PHP $version's .tar.xz release." >&2; exit 1; }
printf '%s  %s\n' 08bc2eba2a588654ade1357174aa646b761556c862dda0678345ee29ed481209 "$archive" |
    shasum -a 256 -c

work="${APPLE_PHP_WORK:-$root/.surface/apple/php-$version/$target/$minimum}"
mkdir -p "$work"
work="$(cd -- "$work" && pwd -P)"
# php-config --includes uses space-delimited flags.
[[ "$work" != *[[:space:]]* ]] || { echo "PHP build path must not contain whitespace." >&2; exit 1; }
src="$(mktemp -d "$work/source.XXXXXX")"
prefix="$(mktemp -d "$work/install.XXXXXX")"
tar -xf "$archive" -C "$src" --strip-components=1
extensions=()
if [[ "$family" == ios ]]; then
    bash "$root/platform/apple/build-php-libs.sh" "$target" "$prefix"
    export LIBZIP_CFLAGS="-I$prefix/include" LIBZIP_LIBS="-L$prefix/lib -lzip -lz"
    export OPENSSL_CFLAGS="-I$prefix/include" OPENSSL_LIBS="-L$prefix/lib -lssl -lcrypto"
    export ZLIB_CFLAGS="-I$SDKROOT/usr/include" ZLIB_LIBS="-lz"
    extensions=(--with-zip --with-openssl --with-zlib)
fi

(
    cd "$src"
    build_triplet="$(SDKROOT="$(xcrun --sdk macosx --show-sdk-path)" CC=clang CC_FOR_BUILD=clang build/config.guess)"
    # Darwin host selects PHP's Mach-O fiber assembler and Darwin libtool.
    # The unversioned host differs from config.guess's versioned build triplet.
    host_cpu="${target%%-*}"
    export CC="$(xcrun --sdk "$sdk" --find clang) -target $clang_target"
    export CXX="$(xcrun --sdk "$sdk" --find clang++) -target $clang_target"
    export AR="$(xcrun --sdk "$sdk" --find ar)"
    export RANLIB="$(xcrun --sdk "$sdk" --find ranlib)"
    export STRIP="$(xcrun --sdk "$sdk" --find strip)"
    export BUILD_CC="$(xcrun --sdk macosx --find clang)"
    export CFLAGS="-O2 -Werror=unguarded-availability"
    export CPPFLAGS="-isysroot $SDKROOT"
    export LDFLAGS="-isysroot $SDKROOT"
    export PKG_CONFIG_PATH= PKG_CONFIG_LIBDIR="$SDKROOT/usr/lib/pkgconfig"
    # The mobile app sandbox cannot spawn child processes.
    export ac_cv_func_fork=no
    ./configure --build="$build_triplet" --host="$host_cpu-apple-darwin" \
        --prefix="$prefix" --enable-embed=static --disable-all \
        --disable-cli --disable-cgi --disable-phpdbg --without-pear \
        --without-pcre-jit --disable-opcache-jit --disable-huge-code-pages \
        --enable-ctype --enable-filter --enable-tokenizer --enable-fileinfo \
        ${extensions[@]+"${extensions[@]}"}
    make -j"${JOBS:-$(sysctl -n hw.logicalcpu)}"
    make install
)

if [[ "$family" == ios ]]; then
    bash "$root/scripts/mobile-ca.sh" "$prefix"
    install -m 644 "$src/LICENSE" "$prefix/share/surface/PHP-LICENSE"
fi
test -s "$prefix/lib/libphp.a"
test -x "$prefix/bin/php-config"
# Require a linkable executable, not just an archive containing unresolved symbols.
php "$root/platform/apple/link-options.php" "$prefix/bin/php-config" "$family"
read -r -a includes <<< "$("$prefix/bin/php-config" --includes)"
read -r -a libs <<< "$("$prefix/bin/php-config" --libs)"
xcrun --sdk "$sdk" clang -target "$clang_target" -isysroot "$SDKROOT" \
    "${includes[@]}" "$root/platform/apple/smoke.c" "$prefix/lib/libphp.a" \
    -L"$prefix/lib" ${libs[@]+"${libs[@]}"} -o "$prefix/embed-smoke"
xcrun --sdk "$sdk" lipo "$prefix/embed-smoke" -verify_arch "$arch"
check_static_php "$prefix/embed-smoke"
printf '%s\n' "$prefix" > "$prefix/install-path"
mv -f "$prefix/install-path" "$work/install-path"
echo "PHP static build and link smoke completed: $prefix"
