# Dev Client

Build a preview client with your project's native Composer plugins and mobile
configuration. The launcher uses Surface Go's pairing protocol and reload
server. Keep the standard Surface Go app for projects that fit its catalog.

The SDK includes a default launcher. To use the separately maintained
[Surface Dev Client](https://github.com/SurfacePHP/dev-client), install it in
the app's Composer project before building:

```sh
# Local SDK and offline catalog
surface plugin add dev-client qr-scanner
```

For a Composer project using the upstream Git repository:

```sh
composer config repositories.dev-client vcs https://github.com/SurfacePHP/dev-client.git
composer require --dev surfacephp/dev-client:dev-main
```

The development builder copies the installed launcher from `vendor` into the
staged SDK. Commit the app's Composer lockfile to pin the launcher version.

## Android on Linux

Install the [Android build tools](../platform/android/README.md). From a native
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
Use **Home** to disconnect. Outstanding operations can still finish on
the device. Their results are discarded once you leave the preview.
If a plugin response is interrupted, the client asks the server whether
that exact request is still pending. Only a positive confirmation allows
one more delivery of the saved result. The device operation itself runs
once. A restarted worker or a server without this check cannot confirm
the previous request.
Restarting the server creates a new token.
Pairing QR codes contain one `server` and one `token` parameter. The
launcher discards late scans after navigation and clears the token if you
edit the server address. Enter the new server's token before reconnecting.

`surface build --dev` defaults to Android on Linux and writes the APK beside
the project as `<directory>.dev.apk`. Only debug APKs are supported.
Do not distribute a Dev Client or use a production account, ID or signing key.
An app installed with the same ID and signing key shares access to existing
app data.

## iOS on macOS

Use the [iOS build prerequisites](../platform/apple/README.md). Set
`SURFACE_APPLE_APP_ID` and `SURFACE_APPLE_LABEL`, then run:

```sh
surface check . --platform ios
surface build --dev . --platform ios
surface dev .
```

The default target is the arm64 simulator. Install the resulting `.app`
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

### Recovering an interrupted reload

If a reload takes longer than the six-second poll timeout, the client asks
for a full snapshot. The server can return the missing startup calls, such
as `Platform.info`, for the same poll and worker for up to 30 seconds. A new
edit or another client's request invalidates that response. User actions
are never resent by this recovery path.

The `pollId` and `recoverPoll` request fields are optional in protocol 1.
Update the preview server and rebuild the device client together to enable
recovery. Older clients and servers still pair; after a slow reload, they
may need a fresh edit to restart the worker. With Composer dependencies
installed, run `php tests/preview-timeout.php` on Linux or macOS to exercise
the real HTTP timeout using a simulated tablet screen and platform reply.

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

## Terminal DevTools

Run `surface dev . --inspect` to see changes to the UI tree (first 150 nodes),
live-reload signal keys and types, preview events, request sizes, timings and
plugin logs on stderr. Unchanged trees and empty ticks are suppressed.
Signals created with `key: false` are excluded. The inspector omits signal
values and node text. Keep node IDs and signal names free of private data.
The application’s own logs and error messages can still contain secrets.

Wrap your PSR-18 client to include outbound HTTP timings:

```php
$client = new Surface\DevHttpClient(new GuzzleHttp\Client());
$response = $client->sendRequest($request);
```

Only requests through the wrapper are traced. It prints method, hostname,
status or failure and duration, without URL paths, queries, headers or bodies.
Outside inspected previews it forwards requests unchanged. No additional
listening port or device rebuild is needed.
