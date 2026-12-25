<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Permissions" width="100%"></a>
</p>

<p align="center"><strong>Check a runtime permission or ask the user to grant it.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/permissions"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/permissions?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Permissions.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add permissions` in the project. With Composer:

```sh
composer require surfacephp/permissions
```

Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

The iOS development backend accepts `camera`, `microphone`, `contacts`
and `notifications`. Provide the corresponding Info.plist usage description
through `SURFACE_APPLE_<key>` for camera, microphone or contacts.
`shouldShowRationale` is always false on iOS. A notification status of
provisional or ephemeral counts as granted. For contacts, `granted` means
full access. A missing usage description rejects a new prompt.

## Usage

For an app that declares camera access, check the current state without prompting:

```php
use Surface\Permissions\Permissions;

Permissions::status('android.permission.CAMERA')->then(function (array $status): void {
    echo $status['granted'] ? 'Granted' : 'Not granted';
});
```

<details>
<summary>API notes and limitations</summary>

Both methods return a `Surface\NativeRequest` resolving to `permission`, `granted`, and `shouldShowRationale`. The permission must be declared in the application's manifest (for example by the QR Scanner plugin). This package declares no permissions of its own. `status()` does not prompt; `request()` explicitly invokes Android's runtime permission dialog for a dangerous permission that is not already granted. Other ungranted permissions cannot be requested this way. Android controls denial and future prompt availability; `shouldShowRationale` does not distinguish every denial state. One permission request can be active at a time.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Windows 10 1903+: checks webcam, microphone, location and contacts via AppCapability. Declare the corresponding package capabilities. Request requires an interactive foreground app; some hosts or capabilities require a UI thread and may reject requests.

Linux has no general Android-style permission API. Use the relevant portal
or application service. On macOS use `camera`, `microphone` or `location`
or the corresponding Android identifiers. Before building the `.app`, set
`SURFACE_MACOS_CAMERA_REASON`, `SURFACE_MACOS_MICROPHONE_REASON` or
`SURFACE_MACOS_LOCATION_REASON` for each permission you request directly.
Run the packaged app and request access from a foreground button. Only one
prompt can be active. Denial resolves with `granted: false`; a timeout
or missing purpose is reported through the error callback.

## Migration to 1.0.0-rc.1

Keep the existing permission names. On Android, iOS and macOS a prompt expires after
120 seconds and the client ignores its late result. Call `status()` again
before retrying. An undeclared permission or an interrupted request rejects
through the error callback. The SDK's `tests/android-checks.php` and
`tests/android-actions.php` exercise camera refusal, rationale and grant.
