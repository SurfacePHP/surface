<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Dev Client" width="100%"></a>
</p>

<p align="center"><strong>Mobile pairing launcher for SurfacePHP development builds</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/dev-client"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/dev-client?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center"><a href="LICENSE">MIT</a> · <a href="https://opencollective.com/surfacephp">Sponsor SurfacePHP</a></p>

Build a preview client with your project's native Composer plugins and mobile
configuration. The launcher uses Surface Go's pairing protocol and reload
server. Keep the standard Surface Go app for projects that fit its catalog.

## Use this launcher

In the local 1.0 kit, run `surface plugin add dev-client qr-scanner`.
Use the matching SDK and rebuild the mobile client. A scan is discarded
if you leave the pairing screen before it returns. Changing the confirmed
server clears the token. Scan a fresh code after restarting `surface dev`.

Use a SurfacePHP SDK with [launcher icon support](https://github.com/SurfacePHP/surface/commit/13922365a6837b5e73d3cf68af901b1c4f65ee7f).
Older SDKs may build their bundled launcher even with the package installed.
In the app project, run:

```sh
composer require --dev surfacephp/dev-client:0.1.1
```

The Android and iOS development builders copy `src/DevClient.php` into the
staged SDK. The package intentionally has no Composer autoload mapping:
the paired project and the mobile launcher run in separate processes.
Without this package the builder keeps its bundled launcher.
Rebuild and reinstall the development app to update its home screen icon.
Hot reload only updates the preview. Android uses an adaptive icon with
a monochrome layer; iPhone and iPad use the PNGs in `branding/ios`.

## Android on Linux

Install the [Android build tools](https://github.com/SurfacePHP/surface/tree/13922365a6837b5e73d3cf68af901b1c4f65ee7f/platform/android). From a native
project with `app.php`, install Composer dependencies and set your development
application ID. Register that ID and debug signing certificate with any
providers that require them.

```sh
composer install
# Optional: enable scanning in the launcher.
composer require surfacephp/qr-scanner
export SURFACE_ANDROID_APP_ID=dev.example.myapp
export SURFACE_ANDROID_LABEL='My App'
surface check . --platform android
surface build --dev . ../myapp-dev.apk --platform android
adb install -r ../myapp-dev.apk
adb reverse tcp:8765 tcp:8765
surface dev .
```

Open **My App (Dev)** and choose **Scan QR code** or **Enter server manually**.
Scanning requires the `qr_scanner` plugin. Confirm the server address and tap
**Connect**. **Native plugins** lists the plugins in this build, and **Wi-Fi and
USB setup** shows commands for connecting to a local server. The default address is
`http://127.0.0.1:8765`. Install `qrencode` on the host for terminal QR output.
Use **Home** to disconnect. Restarting the server creates a new token.

`surface build --dev` defaults to Android on Linux and writes the APK beside
the project as `<directory>.dev.apk`. Only debug APKs are supported.
Do not distribute a Dev Client or use a production account, ID or signing key.
An app installed with the same ID and signing key shares access to existing
app data.

## iOS on macOS

Use the [iOS build prerequisites](https://github.com/SurfacePHP/surface/tree/13922365a6837b5e73d3cf68af901b1c4f65ee7f/platform/apple). Set
`SURFACE_APPLE_APP_ID` and `SURFACE_APPLE_LABEL`, then run:

```sh
surface check . --platform ios
surface build --dev . --platform ios
surface dev .
```

The default target is the arm64 simulator. Use **Enter server manually**
with `http://127.0.0.1:8765` and the token from `surface dev .` on the Mac.
Install the resulting `.app`
from `dist/ios-dev/<target>/` on the simulator. For a physical device set
`SURFACE_IOS_TARGET=aarch64-apple-ios` and use development signing, provisioning
and entitlements for your app. Plugin-specific configuration and extra build
steps still apply. `--dev` and `--release` cannot be combined.

## Where the code runs

`surface dev` is an alias for `surface go`. Windows can also host a preview.
For LAN pairing specify the computer's private IPv4 address, for example
`surface dev . --host 192.168.1.10 --port 8765`. This protocol uses HTTP:
the token, input and plugin results can be read on the network. Prefer USB
forwarding or the simulator. Use only trusted networks and servers with
test data. The server can invoke the enabled device operations.

PHP, Composer autoloading and PHP filesystem access run on the computer.
The device renders snapshots and runs native calls. Device paths are not
host paths. Project files and assets are not copied to the launcher.
Edit PHP without rebuilding. Rebuild after changing native plugins, their
versions, app IDs, permissions, platform settings or allowed operations.
Test final behavior with a normal standalone build.

## Plugin operations

The client includes only installed plugins. Known plugins use an SDK operation
list; stock Surface Go keeps its own list. Stripe preview accepts only test
publishable keys. Use store sandbox accounts for billing.

For a custom plugin, declare the permitted asynchronous `Native::request()`
operations in the **application's** `composer.json`. Use the plugin ID from
`extra.surfacephp.plugin`, not the Composer package name:

```json
{
  "extra": {
    "surfacephp": {
      "devClient": {
        "my_sensor": ["read", "status"],
        "secure_storage": []
      }
    }
  }
}
```

Each entry replaces the default operations for that installed plugin.
An empty list disables remote calls. Unknown plugins start with no operations.
The internal `poll` operation is reserved. Synchronous `Native::call()` and
arbitrary native code downloaded from the server are unsupported.

## Test the launcher

Install dependencies in a checkout of the SDK integration branch. From this
repository run `SURFACE_SDK_SOURCE=/path/to/surface composer test`. This tests
the launcher with a simulated scanner. The SDK's `php tests/dev-client.php`
also covers a live local preview, reload and disconnect.
