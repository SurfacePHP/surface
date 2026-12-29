#!/usr/bin/env bash
# Shared target settings for the PHP and Rust builds.
target="${1:?Specify an Apple Rust target}"
suffix=""
case "$target" in
    aarch64-apple-ios)      arch=arm64; sdk=iphoneos; platform=iPhoneOS; family=ios; triple_os=ios ;;
    aarch64-apple-ios-sim)  arch=arm64; sdk=iphonesimulator; platform=iPhoneSimulator; family=ios; triple_os=ios; suffix=-simulator ;;
    x86_64-apple-ios)       arch=x86_64; sdk=iphonesimulator; platform=iPhoneSimulator; family=ios; triple_os=ios; suffix=-simulator ;;
    aarch64-apple-tvos)     arch=arm64; sdk=appletvos; platform=AppleTVOS; family=tvos; triple_os=tvos ;;
    aarch64-apple-tvos-sim) arch=arm64; sdk=appletvsimulator; platform=AppleTVSimulator; family=tvos; triple_os=tvos; suffix=-simulator ;;
    x86_64-apple-tvos)      arch=x86_64; sdk=appletvsimulator; platform=AppleTVSimulator; family=tvos; triple_os=tvos; suffix=-simulator ;;
    *) echo "Unsupported Apple mobile target: $target" >&2; exit 1 ;;
esac
minimum="${APPLE_DEPLOYMENT_TARGET:-17.0}"
[[ "$minimum" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] || { echo "Invalid deployment target" >&2; exit 1; }
if [[ "$(uname -s)" != Darwin ]]; then
    echo "Apple mobile builds require macOS and the corresponding Xcode SDK." >&2
    exit 1
fi
export SDKROOT="$(xcrun --sdk "$sdk" --show-sdk-path)"
[[ -d "$SDKROOT" ]] || exit 1
clang_target="$arch-apple-$triple_os$minimum$suffix"
if [[ "$family" == ios ]]; then
    export IPHONEOS_DEPLOYMENT_TARGET="$minimum"
else
    export TVOS_DEPLOYMENT_TARGET="$minimum"
fi

check_static_php() {
    local libraries
    libraries="$(xcrun --sdk "$sdk" otool -L "$1")"
    printf '%s\n' "$libraries"
    if grep -Eq '(^|[[:space:]/])lib(php|zip|ssl|crypto)(\.[^/[:space:]]+)?\.dylib' <<< "$libraries"; then
        echo "Unexpected dynamic PHP, libzip or OpenSSL dependency in $1" >&2
        return 1
    fi
}
