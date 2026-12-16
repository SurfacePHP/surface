#!/usr/bin/env bash
# Sourced by build-app.sh for applications using AdMob.
ads_slice=ios-arm64
if [[ -n "$suffix" ]]; then ads_slice=ios-arm64_x86_64-simulator; fi
export SURFACE_ADMOB_FRAMEWORKS="$plugin_build/admob"
swiftc="$(xcrun --sdk "$sdk" --find swiftc)"
export SURFACE_ADMOB_SWIFT_LIBS="${swiftc%/bin/swiftc}/lib/swift/$sdk"
mkdir -p "$SURFACE_ADMOB_FRAMEWORKS"
fetch_ads_framework() (
    set -eu
    name="$1" archive="$2" digest="$3"
    cd "$SURFACE_ADMOB_FRAMEWORKS"
    if [[ ! -f "$archive" ]]; then
        curl -fsSL --retry 2 "https://dl.google.com/googleadmobadssdk/${digest:0:16}/$archive" -o "$archive.part"
        mv "$archive.part" "$archive"
    fi
    echo "$digest  $archive" | shasum -a 256 -c -
    unzip -oq "$archive" "$name.xcframework/$ads_slice/*"
    ln -sfn "$name.xcframework/$ads_slice/$name.framework" "$name.framework"
)
fetch_ads_framework GoogleMobileAds googlemobileadsios-spm-13.13.0.zip \
    9721b8258709181c07ccb886f1acb60d2675e56992f70ef0780161ef2cee555b
fetch_ads_framework UserMessagingPlatform googleusermessagingplatformios-spm-3.1.0.zip \
    90fe6bf3b0f4ce0d0199628c0871de58b6f673375148b98d52348aecc86db231
PHP_LINK_LIBS+=" framework=GoogleMobileAds framework=UserMessagingPlatform sqlite3 z"
for framework in AdSupport AudioToolbox AVFoundation CFNetwork CoreGraphics CoreMedia CoreTelephony \
    CoreVideo JavaScriptCore MediaPlayer MessageUI MobileCoreServices Network QuartzCore SafariServices \
    Security StoreKit SystemConfiguration WebKit; do
    PHP_LINK_LIBS+=" framework=$framework"
done
