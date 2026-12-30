# SurfacePHP plugins

SurfacePHP and its SDK install without plugin packages or plugin binaries.
Surface Go is a separate preview app with 33 built-in packages.
The RC.6 kit offers 84 optional plugins plus Dev Client. The [50 additional
packages](../packages/README.md) have individual examples and requirements.
Build a custom client for additional native modules. Rebuild native Android
and iOS apps with RC.6 to use [Archive and WebSocket](plugin-platforms.md#mobile-php-in-rc6).

## Install a plugin

With the local 1.0 release candidate, install a package from the matching
offline catalog in a new Surface project:

```sh
surface new hello
cd hello
surface plugin list
surface plugin add device
surface check .
```

Use `surface plugin remove device` to remove it or `surface plugin sync`
to restore dependencies after copying a managed project. In Studio, enter
the full package name (`surfacephp/device`). Keep the local kit available
for its catalog and native assets. See [migration](migration-1.0.md)
for existing projects and custom Composer configurations.

With a newer kit, use `surface plugin update --dry-run` in a managed
project to review the SDK and package versions and verify local archives.
`surface plugin update` applies them together after Composer succeeds.
It preserves the package selection, rejects downgrades and never contacts
Packagist. `add`, `remove` and `sync` also check for a newer SDK pin or
a newer locked version of a package they would install. Rebuild the app
and any custom Dev Client after an upgrade.

### Published packages

```sh
surface new hello
cd hello
composer require surfacephp/device
surface check .
```

For published versions, Composer installs the selected package and its dependencies. The runtime
provides `surfacephp/surface`. Commit `composer.lock` and run `composer install`
after cloning. No local package repository is required.

When a selected plugin needs a prebuilt native library, the first check, run
or build downloads just that platform's library. Surface verifies its SHA-256
against the installed release and caches it for reuse. `SURFACE_PLUGIN_CACHE`
can point to a manually populated cache for offline builds.

For an older project, remove the `.surface/packages/*` path repository from
`composer.json` and update the selected packages through Composer before
removing the old offline copies.

## Declaring native dependencies

These fields require a mobile builder with plugin dependency support. Put
them in the plugin's `composer.json`, under `extra.surfacephp`, next to
the existing plugin ID and platform implementation:

```json
{
  "plugin": "example",
  "android": {
    "class": "dev.example.Plugin",
    "sources": "android",
    "libraries": ["libs/helper.jar", "libs/widget.aar", "libs/resources.dex"],
    "metadata": {"dev.example.appId": {"env": "SURFACE_EXAMPLE_APP_ID"}}
  },
  "ios": {
    "frameworks": ["StoreKit"],
    "libraries": ["sqlite3"],
    "infoPlist": {"ExampleAppID": {"env": "SURFACE_EXAMPLE_APP_ID"}}
  }
}
```

- Android local libraries must be regular files inside the installed package.
  The SDK ships a host tool built from the pinned NSH CLI's `android` modules.
  It merges AAR manifests, assets, resources and JNI libraries and packages
  JAR and DEX code without Gradle. Provide all dependencies. DEX files are
  runtime inputs, not a Java compile classpath.
- For transitive dependencies, add `android.maven`, for example
  `["com.google.zxing:core:3.5.3"]`. Only fixed coordinates from Google Maven
  or Maven Central are supported. This switches the whole app to the Android
  Gradle plugin, including any local libraries. Install Gradle 8.14.5 with
  JDK 17 or 21, or point `GRADLE` at its executable. No plugin build scripts
  are loaded. Conflicting direct versions fail the build.
- For static iOS binaries, `ios.xcframeworks` maps each framework name to
  `{"url":"https://example.org/Widget.zip","sha256":"<64 lowercase hex digits>"}`.
  The ZIP must contain `Widget.xcframework/ios-arm64/Widget.framework/` and
  its `ios-arm64_x86_64-simulator` counterpart. Use `weakFrameworks` for
  optional Apple frameworks. Dynamic XCFrameworks are not supported.
- Android `metadata` and iOS `infoPlist` values may be strings, booleans,
  integers or `{"env":"SURFACE_EXAMPLE_APP_ID","pattern":"[0-9]+"}`.
  Patterns are optional and match the entire value. Environment variables
  must start with `SURFACE_<UPPERCASE_PLUGIN_ID>_`. Use only public values;
  they are embedded in the application.

## Contributing to the plugin catalog

See [Contributing](wiki/Contributing.md) for source setup.
For a local Linux candidate, start from a recursive checkout, build the
embedded runtime, then run:

```sh
export CARGO_BUILD_JOBS=1
bash scripts/build-plugins.sh linux
bash scripts/build-linux-sdk.sh
php scripts/package-sdk-release.php dist/surface-sdk-release linux-x64 dist/private
php tests/sdk-release.php dist/surface-sdk-release dist/private
SURFACE_ANDROID_OUTPUT="$PWD/dist/surface-go.apk" bash apps/surface-go/build-android.sh x86_64 arm64-v8a
php tests/private-artifacts.php dist/private/surface-sdk-linux-x64.zip dist/surface-go.apk
```

See the [private beta acceptance record](private-beta-audit.md) for per-package
evidence and outstanding hardware checks.

## Shared plugin skeleton

From a recursive SDK checkout, use the pinned
[plugin skeleton](https://github.com/SurfacePHP/plugin-skeleton):

```sh
composer plugin:new -- example-device --android
composer plugin:new -- example-widget --feature editor
composer plugin:adopt -- plugins/*
composer plugin:check
composer plugin:sync -- plugins/* --sdk '^1.0'
```

Creation refuses existing directories. Adapt the generated PHP API to your
component or service. The Android example includes a working ping operation.
`plugin:adopt` previews shared defaults for existing packages. Add `--write`
to fill missing or wildcard PHP and SDK requirements and add missing ignore
rules. Repeating the command on migrated packages makes no changes.
`plugin:check` validates all checked-out packages or the paths you pass.
`plugin:sync` previews an SDK requirement change; add `--write` to apply it.
It does not regenerate implementations. Update the skeleton submodule once
to share new checks and templates across the SDK checkout.

After `composer install --working-dir=apps/surface-go`, run
`php tests/plugin-packages.php dist/surface-sdk-dev/surface` to check
the installed feature bindings against the full SDK catalog.

## Native plugins

The Device plugin is maintained independently. For local SDK development,
place its checkout at `plugins/device/` before running
`scripts/build-plugins.sh` or `tests/plugins.sh`.

```json
{
  "name": "surfacephp/device",
  "extra": {
    "surfacephp": {
      "plugin": "device"
    }
  }
}
```

The application developer installs only the packages they need. Packaging
discovers installed packages from Composer's installed metadata, and
includes only the corresponding native libraries. The project SDK and
native plugin artifacts are separate; an application that does not install
Device must not contain its native library.

## Optional runtime features

Desktop SDKs ship a minimal app runner and a full development runner.
`surface build` selects Core for projects with no requested NSH extensions.
Linux builds with a source checkout, Android source builds and iOS project
builds compile just the selected extensions. Other desktop builds select
the full runner when any extension is requested.
`surface run` and Surface Go retain the full catalog.
Set `SURFACE_SOURCE_ROOT` to use a matching checkout from an installed Linux
SDK. An Android template inherits its source APK's feature set. To include
missing features set `SURFACE_ANDROID_FORCE_SOURCE=1`.
Set `SURFACE_FULL_RUNTIME=1` to build with all runtime features.

Standalone plugins use their own native backends. Installing `surfacephp/camera`,
for example, enables `Surface\Camera\Camera` without linking NSH Camera.
To call `Nsh::call('Camera.available')` directly, explicitly request `camera`.
Packages named `surfacephp/<feature>` without a plugin ID enable that feature.
Projects and packages can declare features in `composer.json`:

```json
{"extra":{"surfacephp":{"features":["charts","speech"]}}}
```

Supported names: `clipboard`, `files`, `haptics`, `notifications`, `network`,
`camera`, `location`, `photos`, `push`, `share`, `speech`,
`editor`, `rich-editor`, `charts`, `terminal`, `highlight`, `math`, `emoji-picker`.
Run `php scripts/plugins.php features <project>` to inspect the selection.
Check the packaged binary's `--nsh-api` before relying on optional components.
`files` enables Picker and FileDialog. The Photos package requests both
`photos` and `files` for library access and `Photos::pick()` respectively.
The separate `surfacephp/files` plugin is not required. `network` includes the network kind
in `Platform.info`. Core retains editing operations like paste, URL handling,
local app storage and the layout and platform information needed by the UI.

## QR scanner

Install `surfacephp/qr-scanner` from the private plugin checkout and rebuild
the Android app. The Android builder adds the camera permission and SHA-256
verified ZXing Core only when requested by an installed plugin.
`Surface\QrScanner\QrScanner::scan()` returns a `NativeRequest` resolving
to a string or `null` on cancellation. Use `scan(includeBarcodes: true)`
for barcodes as well. Surface Go pairing uses QR only.

## Application API

```php
use Surface\Device\Device;

$info = Device::info();
```

Plugin authors use the core `Surface\Native` bridge; application
developers normally use the typed PHP API of their selected plugin.

## Android App Links

A plugin implementing an exported static `Entry` activity nested in its Android
class can set `extra.surfacephp.android.appLinks` to `true`. The build adds a
separate auto-verified HTTPS filter for `/open/` only when
`SURFACE_<UPPERCASE_PLUGIN_ID>_HOST` is set to a lowercase DNS name. Read the
configured host from the activity metadata `dev.surfacephp.appLinks.host`.
Check the exact URI, verified domain state and user preference even on explicit
intents. Publish a matching Digital Asset Links association for the package ID
and signing certificate on a domain you control.

## Desktop connection settings

A native package can declare an optional list in `extra.surfacephp`:

```json
{
  "plugin": "sample_service",
  "desktopSettings": ["origin", "rpId", "ca"]
}
```

For this plugin ID, `surface check`, `run` and `build` read only declared fields:
`SURFACE_SAMPLE_SERVICE_ORIGIN` (HTTPS origin with an optional port),
`SURFACE_SAMPLE_SERVICE_RP_ID` (lowercase relying party domain), and
`SURFACE_SAMPLE_SERVICE_CA_FILE` (absolute path to one PEM CA certificate).
Only supplied settings appear in `sample_service.settings.json` in the
directory named by `SURFACE_PLUGIN_DIR`. On macOS, packaged apps keep the
JSON in `Contents/Resources/plugins` and the signed libraries in
`Contents/Frameworks/plugins`. Other desktop builds and `run`/`check` keep
settings next to the plugin library. A certificate
is exported as public PEM; a key, certificate chain or additional text fails
the build. No settings file is created if all fields are absent.

These values ship in the application. Do not use them for credentials.
Validate them again in the native implementation, use a fixed destination
for sensitive calls, verify TLS and handle missing configuration explicitly.
Changing a packaged setting requires rebuilding and signing the app again.
Existing plugins without `desktopSettings` keep their previous behavior.

## Native ABI v1

Linux, Windows, macOS and Android shared libraries use a small C ABI.
Each library exposes:

```c
uint32_t surface_plugin_abi_version(void);
const char *surface_plugin_id(void);
char *surface_plugin_call(const char *operation, const char *json_payload);
void surface_plugin_free(char *response);
```

The response is UTF-8 JSON with either `{"ok":true,"value":...}` or
`{"ok":false,"error":"..."}`. Plugin-owned response memory is freed by the
plugin, and the host keeps the loaded library alive while using its
functions.

Desktop libraries may also export `void surface_plugin_shutdown(void)`.
The 1.0.0-rc.1 host calls it once on the dispatch thread at the end of a
native PHP session or when the Linux Web bridge closes. Release outstanding
operations and stop any helper processes promptly. Keep cleanup idempotent,
avoid calling PHP and handle forced process termination separately. The four
required symbols and ABI number remain unchanged. Older hosts ignore this hook.

Native plugins are trusted application code, not a sandbox for arbitrary
downloaded code. The runtime loads explicitly packaged libraries from the
configured plugin directory. Android packages the relevant `.so` in each
ABI's native-library directory. Production distribution must use the
platform's signing and application permissions.

The host supports immediate responses and asynchronous request handles.
PHP uses the same `NativeRequest` interface on all platforms:

```php
use Surface\Biometrics\Biometrics;

Biometrics::authenticate()->then(
    fn (bool $authenticated) => $status->set($authenticated ? 'Authenticated' : 'Cancelled'),
    fn (Throwable $error) => $status->set($error->getMessage()),
);
```

The Android implementation registers only selected Composer plugin classes
and manifest permissions. iOS/tvOS link selected implementations statically.
Linux, Windows and macOS load packaged native libraries. See
[platform capabilities](plugin-platforms.md) for available operations and
verification status.
