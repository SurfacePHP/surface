# Android MVP (PHP 8.5.12 / NSH)

SurfacePHP has an experimental Android APK build for arm64-v8a and x86_64.
The APK is built, statically verified and interactively tested on Android 15
x86_64 and a physical Android 16 ARM64 phone.
The Android runtime uses the same PHP bridge as desktop, rendered by the NSH Android backend (`nsh-platform-android`, `libnsh.so`, `com.longbridge.nsh`).

## Build embedded PHP

The initial target is Android API 33. Use NDK r25c (`25.2.9519653`) on Linux x86_64. No global installation
is performed by `build-php.sh`. With a preinstalled SDK/NDK, run:

```sh
export ANDROID_SDK_ROOT="$HOME/Android/Sdk"
export PHP_SOURCE_ARCHIVE="$PWD/.surface/php-8.5.12/php.tar.xz"
bash platform/android/build-php.sh arm64-v8a
bash platform/android/build-php.sh x86_64
```

Alternatively, obtain the standalone [NDK r25c](https://dl.google.com/android/repository/android-ndk-r25c-linux.zip)
and set `ANDROID_NDK_HOME` to its extracted directory. The release archive is
SHA-256 verified. The script builds from a fresh extraction, with target
compilers and target-only pkg-config paths. It produces ABI-specific
`libphp.so`, headers and a host-executable `php-config` under
`.surface/android/php-8.5.12/<abi>/install/`. RC.6 links libzip 1.12.1
and OpenSSL 3.5.10 statically and uses the NDK zlib API. Install CMake,
Perl, make and pkg-config on the build host. Supply `LIBZIP_SOURCE_ARCHIVE`
and `OPENSSL_SOURCE_ARCHIVE` to reuse verified local tarballs. See
[mobile PHP](../../docs/plugin-platforms.md#mobile-php-in-rc6) for CA inputs.
Rebuild the PHP prefix and APK template together before repackaging apps.

An initial arm64 compile exposed a PHP configure false positive: Bionic has
internal `__res_nsearch` and `__dn_skipname` symbols, but the NDK's public
`resolv.h` lacks those APIs and `struct __res_state`. The script removes their
generated feature defines so that PHP uses the public `res_search` path.
Full DNS record/MX enumeration is intentionally unavailable in this build.

### On-device smoke test

After the x86_64 build succeeds, compile a standalone embedded-PHP
executable (use the equivalent arm64 compiler and prefix for a real
arm64 device):

```sh
prefix="$PWD/.surface/android/php-8.5.12/x86_64/install"
bin="$ANDROID_NDK_HOME/toolchains/llvm/prebuilt/linux-x86_64/bin"
"$bin/x86_64-linux-android33-clang" $("$prefix/bin/php-config" --includes) \
  platform/android/smoke.c -L"$prefix/lib" -lphp -o "$prefix/smoke"
adb push "$prefix/lib/libphp.so" "$prefix/smoke" /data/local/tmp/
adb shell 'chmod 700 /data/local/tmp/smoke && LD_LIBRARY_PATH=/data/local/tmp /data/local/tmp/smoke'
```

Exit status zero verifies PHP startup, JSON, ZIP round trip, zlib, OpenSSL and shutdown. This
is not an APK test, and the device must be online and match the chosen ABI.

## Build the APK

Prerequisites: the ABI-specific PHP builds above, Android SDK platform 36
and build-tools 36.0.0, NDK r25c, stable Rust with the
`aarch64-linux-android` and `x86_64-linux-android` targets, JDK 21,
Git and PHP 8.4+. Composer is not required to package the SDK itself;
install any application-specific dependencies in the project beforehand.
The APK targets Android 33; building against SDK 36 does not change the
native API level. No global renderer tool or nightly Rust is required.

```sh
export ANDROID_SDK_ROOT="$HOME/Android/Sdk"
export ANDROID_NDK_HOME="$ANDROID_HOME/ndk/25.2.9519653"
bash platform/android/build-apk.sh
```

Output: `dist/surface-android.apk`. Pass `arm64-v8a` or `x86_64` as
a positional argument to build a single-ABI APK. The default app is the
counter example. To package another single-file app, set
`SURFACE_ANDROID_APP` to its path; its packaged path is `app/main.php`
via a bootstrap which also supports the historical
`dirname(__DIR__).'/vendor/autoload.php'` SDK loader.

To build a project containing `app.php`, use the installed Linux SDK command:

```sh
export SURFACE_ANDROID_APP_ID=dev.example.myapp
export SURFACE_ANDROID_LABEL="My App"
dist/surface-sdk-release/surface build-android /path/to/project /path/to/myapp.apk
```

When the SDK contains its prebuilt `android/` template, this command
packages the project using Android SDK 36 and the JDK, without Rust,
Cargo, the NDK or a source checkout. Runtime contributors can create this
template from a plugin-free dual-ABI APK. The default build contains Core;
set `SURFACE_FULL_RUNTIME=1` for a template with every NSH extension.

```sh
bash platform/android/build-apk.sh
bash scripts/build-android-sdk.sh dist/surface-android.apk
bash tests/android-libraries.sh dist/surface-sdk-release/android
```

The exporter builds the host-side `surface-android-libraries` tool from
the same pinned checkout's `nsh-cli/src/android` modules. Local JAR, AAR
and DEX inputs use this tool, `unzip`, `aapt2`, `javac` and `d8`.
The template's `host-api.jar` supplies the `SurfacePlugin` interface on
the compile classpath. Its classes already exist in the host DEX, so the
JAR is never packaged with applications.
The template keeps the four precompressed `libnsh.so` and `libphp.so`
entries for both ABIs in `runtime.zip`. The packager verifies the archive
against `runtime.json`, copies the compressed bytes into the new APK,
and verifies the uncompressed SHA-256 of each library in the output.
Project files, plugins, DEX and signatures are packaged separately.
Run `php tests/android-runtime-archive.php dist/surface-sdk-release/android/surface-android-libraries`
to exercise this path with synthetic inputs, or add
`--source-apk dist/surface-android.apk --repeat 3` to time the payload
step on a plugin-free template.
Only packages declaring Maven coordinates require Gradle. See
[native dependencies](../../docs/plugins.md#declaring-native-dependencies).
Gradle uses one worker by default. Set `SURFACE_GRADLE_WORKERS` to a
positive integer up to 99 to change this for a build.

The exporter rejects APKs with installed plugins and omits the example
PHP application. The application packager adds only selected Composer
plugins. If the template lacks a requested NSH feature, use a source build:
`SURFACE_ANDROID_FORCE_SOURCE=1` and `SURFACE_SOURCE_ROOT` to the checkout,
or pass `SURFACE_ANDROID_PROJECT` and `SURFACE_ANDROID_OUTPUT` to
`platform/android/build-apk.sh`. Project builds require an explicit app ID
and label; the default counter retains its original identity.
The packager includes app-local PHP code, assets and installed dependencies,
excluding `.git`, `.env`, `.env.*`, and top-level `dist`, `build`, `target` and
`.surface` outputs. Symlinks are rejected. Empty directories are not packaged.

The script uses the pinned NSH revision (`nsh-platform-android`,
`com.longbridge.nsh`, `libnsh.so`); it clones NSH into
`.surface/nsh-7b4d3a7` or accepts an existing checkout via `NSH_SOURCE`.
The release build keeps the symbol table in Cargo's
`target/<triple>/release/libsurface.so` for crash analysis. The APK contains
the stripped copy as `lib/<abi>/libnsh.so`.
It compiles the Rust library with the correct NDK target linker and PHP
headers for each ABI. Neither the desktop `Cargo.lock`
nor the global Cargo registry is modified.

The APK includes native `libnsh.so` (SurfacePHP plus the NSH Android
backend), its `libphp.so` dependency, `com.longbridge.nsh` Java and the
application PHP/SDK files. On first launch after installation or update,
`SurfaceActivity` extracts the PHP files into private no-backup storage and
atomically publishes the complete directory. Subsequent launches reuse it
by Android's `lastUpdateTime`, even when development builds reuse a version code.
Before starting the native render thread the activity
hands NSH the live `NshView` handle and staged `app.php` entry; the Android
startup handler then opens that extracted file. Desktop CLI startup remains
unchanged. Required JNI symbols are verified. The bootstrap sets `SURFACE_AUTOLOAD` to the bundled SDK loader and
changes the working directory to the application directory. Treat the extracted
code as read-only. Use `getenv('SURFACE_DATA_DIR')` for the
application's private persistent Android files directory. The activity uses
single-task launching to avoid duplicate native instances, but Android may
still recreate or terminate the application process.

The build aligns and signs the APK using a local development key in
`.surface/android/apk/debug.keystore`, verifies the signature and checks
native library dependencies against the NDK API-33 stubs.

### Install and test

```sh
adb devices -l
adb install -r dist/surface-android.apk
adb shell am start -n dev.surfacephp.app/.SurfaceActivity
adb logcat -d -s AndroidRuntime SurfacePHP
```

The counter should initially show `Count: 0`. Tap Increment twice and
verify `Count: 2`. This is a manual device test, not covered by the static
APK validator. If `emulator-5554` is offline, open Android Studio Device
Manager, cold-boot the emulator (or reconnect the physical device and
approve USB debugging) and wait until `adb devices -l` reports `device`;
then run the commands above.

An automated equivalent uses ADB touch events and OCR of actual screenshots:

```sh
php tests/android-gui.php --serial emulator-5554
```

Use `--port` for a separate ADB server. The script installs the development
APK on the explicitly selected device, starts the counter activity, taps
Increment twice and saves screenshots/logcat under `.surface/android/gui-test/`.

## Local evidence

The cross-build used the standalone Android NDK r25c, SDK platform 36
and stable Rust targets `aarch64-linux-android` and `x86_64-linux-android`.
For an isolated NDK installation, set `ANDROID_NDK_HOME` to its root.

**Historical validation (before the RC.6 PHP changes):** both `arm64-v8a` and `x86_64` PHP builds completed successfully
using that NDK and the pinned PHP release archive. The installed `php-config`
worked on the build host, and the resulting native shared objects were
identified by `file` as Android API-33 ELF binaries for their corresponding
architectures. `llvm-readelf -d` showed `SONAME=libphp.so` and only
`libm.so`, `libdl.so`, and `libc.so` as dependencies on both ABIs.
Both the standalone smoke executable and the existing `runtime/php_bridge.c`
also compiled and linked against these headers and libraries; the bridge was
linked with `-shared -fPIC -Wl,--no-undefined`.

Build output: `.surface/android/php-8.5.12/{arm64-v8a,x86_64}/install/`.

**APK validated:** the dual-ABI APK was assembled, aligned, signed and
verified using SDK 36 without installing global tooling. `aapt dump badging`
identified `dev.surfacephp.app`, Android API 33 and both native ABIs.
The payload validator found the Android JNI startup symbol and `JNI_OnLoad`
in both `libnsh.so` libraries. Each requires `libphp.so` plus the Android
system `libamidi`, `libandroid`, `libc`, `libcamera2ndk`, `libdl`, `liblog`,
`libm` and `libnativewindow` libraries. All dependencies are present in the
APK or the API-33 NDK stubs. Both PHP shared objects have SONAME `libphp.so`
and require only `libc`, `libdl` and `libm`. The desktop Rust test suite
also passed after the library entry-point split.

**Device test passed:** a separate Android 15 x86_64 emulator was installed
and booted locally. The original APK exposed several runtime failures,
including a missing PHP DNS function at dynamic load time. After correcting
the cross-build and GLES startup, the rebuilt dual-ABI APK passed:

```text
ANDROID: rendered Count: 0
ANDROID: tap 1 rendered Count: 1
ANDROID: tap 2 rendered Count: 2
Android GUI interaction tests passed
```

The test used `php tests/android-gui.php --serial emulator-5560 --port 5038`,
with screenshots in `.surface/android/gui-test/counter-{0,1,2}.png`.
The activity remained resumed after both taps. The corrected artifact is
`dist/surface-android-0.1.0-fixed.apk`.

**Physical ARM64 test passed:** Android 16 device model 25080RABDG
initially exposed EGL surface recreation and strict ESSL3 shader issues.
After those fixes, the signed APK installed on the phone, its EGL window
attached, and the user interacted with the counter. The captured native
screen showed `Count: 28`; scoped logcat recorded touch releases without a
shader compilation panic. Evidence: `.surface/android/phone-test/shader-fixed.png`.
The latest verified physical-device artifact is
`dist/surface-android-0.1.0-arm64-tested.apk`.

This API-33/NDK-r25c prototype also does not establish compatibility with
current Play Store target-SDK or 16 KiB memory-page requirements.
