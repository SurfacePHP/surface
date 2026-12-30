# macOS native desktop (experimental)

The [ARM64 candidate build](https://github.com/SurfacePHP/surface/actions/runs/51826988418/job/160236050719)
ran on macOS 15. It built the SDK, tested the signed plugin libraries,
opened the native window and checked a class and an animation. The candidate
uses ad hoc signing for development. Developer ID signing, notarization and
Intel execution require separate verification.

## Build the SDK on a Mac

Install Apple Xcode command-line tools (`xcode-select --install`), PHP 8.4.1+,
Composer, PHP with zlib, CMake, Perl, pkg-config, Rust/Cargo and the native Rust target. Build on a native Apple Silicon or
Intel host (do not mix Rosetta and native toolchains), with the checkout path
free of whitespace.

```sh
rustup target add aarch64-apple-darwin  # Intel: x86_64-apple-darwin
bash platform/macos/build-php.sh
bash platform/macos/build-sdk.sh
```

PHP 8.5.12 is downloaded from php.net and its SHA-256 verified; alternatively
set `PHP_SOURCE_ARCHIVE` to that exact release archive. The build uses the
Apple SDK, a deployment target of macOS 14.0 (required by NSH), and a separate
prefix for each host architecture. It enables the Embed shared SAPI plus PHP
CLI with built-in modules including JSON, ctype, session, PDO/SQLite, XML,
DOM, mbstring, OpenSSL and ZIP. Composer's artifact repository requires
`ext-zip`, including when it runs under `php -n`. The build verifies and
statically links OpenSSL 3.5.10 and libzip 1.12.1. Set `OPENSSL_SOURCE_ARCHIVE`
and `LIBZIP_SOURCE_ARCHIVE` to absolute paths to the corresponding `.tar.gz`
files for an offline build. The runtime uses system zlib and has no Homebrew
library dependencies. The configuration omits the curl and intl extensions.
NSH and Rust dependencies come from the locked Cargo dependency graph.

The SDK is created at `dist/surface-sdk-macos-arm64` or
`dist/surface-sdk-macos-x86_64`. The template includes a native `.app`, PHP
CLI, `libphp.dylib`, SDK source and project template.
The linker uses `@rpath/libphp.dylib` and
`@executable_path/../Frameworks`; the SDK builder checks the native architecture,
rejects non-system dylib dependencies and ad-hoc signs the native binaries
and bundle. There is no universal binary or cross-compilation workflow yet.

## Run, check and package

```sh
sdk="$PWD/dist/surface-sdk-macos-$(uname -m)"
"$sdk/surface" new /tmp/MyProject
"$sdk/surface" check /tmp/MyProject
"$sdk/surface" run /tmp/MyProject
SURFACE_MACOS_APP_ID=dev.example.myapp \
SURFACE_MACOS_LABEL="My App" \
    "$sdk/surface" build /tmp/MyProject /tmp/MyApp.app
open /tmp/MyApp.app
```

The SDK command can be used without a Rust toolchain or PHP installation after
building; creating an `.app` uses bundled PHP and the macOS `plutil` and `codesign` tools.
Install Composer dependencies in the project beforehand. The packager copies
the project into `Contents/Resources/app`, omitting `.env` files, VCS state and
common build outputs, rejects symlinks, and signs the staged plugin libraries and final app.
Plugin dylibs go in `Contents/Frameworks/plugins`. Public settings, including
`force-update.json`, go in `Contents/Resources/plugins` and are covered by
the app signature. Rebuild the app to change them. The launcher selects both
directories relative to its executable, so moving the signed app is safe.

The native launcher determines its bundle location at runtime, sets
`SURFACE_AUTOLOAD`, and launches the Rust runtime with the selected PHP entry
point. The template also contains a sample application. The packaged app is
read-only application content; do not store persistent state inside the bundle.
Local ad-hoc signing is for development. Developer ID signing, hardened runtime
and notarization are separate, untested distribution steps.

Build a project-specific `.app` to test permissions. The installed camera,
location, speech and Bluetooth features supply default explanations; set
`SURFACE_MACOS_CAMERA_REASON`, `SURFACE_MACOS_LOCATION_REASON`,
`SURFACE_MACOS_MICROPHONE_REASON`, `SURFACE_MACOS_SPEECH_REASON` or
`SURFACE_MACOS_BLUETOOTH_REASON` to give the user the purpose in your app.
With Permissions alone only explicit camera, location and microphone reasons
are included. A missing usage description rejects a new prompt in the plugin.
`php tests/apple-privacy.php` checks key selection and the absence of
unrelated keys with stand-ins for the Apple command-line tools.

On macOS, verify the builder's headless checks succeed, then move the SDK
to a different directory and check again. Open the packaged app and confirm the
sample counter renders and changes from 0 to 2 after two clicks. Test on each
architecture before claiming native support.

`platform/macos/stage-ios.sh` includes the current working sources in the
iOS builder. It also works from a restored source snapshot. Run
`php tests/ios-builder.php` with PHP 8.4+ with ext-zip to check the archive,
Cargo metadata and generated registry without Xcode. Compiling and running
the resulting mobile app requires Xcode and the iOS SDK. The installed iOS
builder reuses the SDK's production PHP files and Composer dependencies.
It does not run Composer for every bundle. Install the app's own dependencies
before building. The first native build may still fetch PHP sources, Cargo
crates and any configured XCFrameworks. For offline local
package installation, set `SURFACE_COMPOSER_PHAR` to the verified Composer
2.11.3 PHAR when building the SDK and package it with a local catalog.

## System WebKit feasibility

macOS has a system `WKWebView` in the WebKit framework. The existing
`runtime/web.rs` GUI path uses GTK and WebKitGTK and cannot display a macOS
window. A macOS implementation can use native AppKit `NSWindow`, `WKWebView`
and an ephemeral `WKWebsiteDataStore`, with the existing Rust backend
starting the packaged PHP CLI on loopback. Use `WKNavigationDelegate` to
restrict navigation to the authenticated local origin, disallow popups and
stop the backend when the app closes. Linux's `prctl` parent-death handling
also needs a macOS replacement for abnormal launcher exits. Web mode is not
implemented by this SDK.

## Upstream references

- PHP's [Embed SAPI configure](https://github.com/php/php-src/blob/php-8.5.12/sapi/embed/config.m4)
  and [Makefile.global](https://github.com/php/php-src/blob/php-8.5.12/build/Makefile.global)
  define the Darwin `libphp.dylib` target and install name.
- NSH `nsh-platform-macos` `run_app` is called on the main thread.
- Apple documentation:
  [Placing content in a bundle](https://developer.apple.com/documentation/xcode/placing-content-in-a-bundle),
  [run-path dependent libraries](https://developer.apple.com/library/archive/documentation/DeveloperTools/Conceptual/DynamicLibraries/100-Articles/RunpathDependentLibraries.html),
  [WKWebView](https://developer.apple.com/documentation/webkit/wkwebview),
  [WKNavigationDelegate](https://developer.apple.com/documentation/webkit/wknavigationdelegate),
  [WKWebsiteDataStore](https://developer.apple.com/documentation/webkit/wkwebsitedatastore),
  and [notarizing macOS software](https://developer.apple.com/documentation/security/notarizing-macos-software-before-distribution).
