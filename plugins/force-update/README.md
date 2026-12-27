<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Force Update" width="100%"></a>
</p>

<p align="center"><strong>Check the installed build against your minimum supported version.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/force-update"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/force-update?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/ForceUpdate.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the local 1.0.0-rc.1 kit, run `surface plugin add force-update` in
the app directory. With Composer:

```sh
composer require surfacephp/force-update
```

Rebuild your Android app (API 33+).

The iOS development backend compares positive integer `CFBundleVersion`
values. Dotted build strings are rejected. Set `SURFACE_APP_STORE_ID` to
your positive decimal App Store ID when building to enable `openStore()`.
Call it in the foreground. A declined handoff returns `false`; no response
within 15 seconds rejects the request. The SDK's `tests/apple-callbacks.php
--package force-update` tests the comparison and handoff without opening
the store.

## Usage

Compare the installed `versionCode` with build 42 before offering a Play Store link:

```php
use Surface\ForceUpdate\ForceUpdate;

ForceUpdate::check(minimum: 42)->then(
    static function (array $build): void {
        echo $build['required'] ? 'Update required' : 'Supported';
    },
    static fn (Throwable $e) => error_log('Cannot check the installed build'),
);
```

<details>
<summary>API notes and limitations</summary>

Minimum Android build check and Play Store handoff. Supply your trusted minimum versionCode. check returns installed, minimum and required; enforce it in your own UI. In Go this checks the preview client.

- `ForceUpdate::check(int $minimum)`
- `ForceUpdate::openStore()`

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

On Linux, Windows and macOS the local 1.0.0-rc.1 CLI writes the app's build
number and public download page next to the selected library. Configure the
environment when building or running the app from the CLI. Example on Linux:

```sh
SURFACE_APP_BUILD=42 SURFACE_UPDATE_URL=https://example.org/download \
  surface build . ../Example
```

Use positive integer build numbers and an HTTPS URL without credentials.
These values ship in the bundle and must be public. `check()` and
`openStore()` reject a missing build and missing page respectively. Call
`openStore()` from a user action, and handle a rejected request if the system
cannot open a browser. A successful handoff leaves installation to the user.

Migration: existing libraries compiled with the same Cargo variables retain
their defaults. To use one binary for several apps, update the SDK and this
package together, remove the old override from your project plugin cache and
rebuild each app with its own settings. The PHP signatures are unchanged.
