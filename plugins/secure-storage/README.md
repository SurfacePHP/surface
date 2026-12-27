<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Secure Storage" width="100%"></a>
</p>

<p align="center"><strong>Store small secrets using the platform’s protected storage.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/secure-storage"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/secure-storage?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/SecureStorage.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

```sh
composer require surfacephp/secure-storage
```

With the local 1.0 candidate SDK use `surface plugin add secure-storage`.
Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

## Usage

Check for a saved session without printing its value:

```php
use Surface\SecureStorage\SecureStorage;

SecureStorage::get('session')->then(
    static fn (?string $token) => print($token === null ? 'Sign in' : 'Session found'),
    static fn (Throwable $error) => print('Storage unavailable'),
);
```

<details>
<summary>API notes and limitations</summary>

Use `SecureStorage::set($key, $value)` to save a value and `SecureStorage::delete($key)` to remove it.

Call these operations in sequence when one depends on another. Each returns a `Surface\NativeRequest`. Missing entries return `null`; failures are delivered through the request's error handler.

Values (up to 65,536 UTF-16 code units) are encrypted using AES-256-GCM with an Android Keystore key, a fresh provider-generated IV and the logical key as authenticated associated data. Logical keys must be nonempty and at most 256 UTF-16 code units; their SHA-256 digests identify app-private preference entries. No additional permissions are needed. Keystore hardware backing is device-dependent. Ciphertext copied by Android backup cannot be decrypted if the original Keystore key is lost; reads fail in that case. Deletion removes the stored entry, without claiming physical secure erasure.

</details>

## Platforms and recovery

- Android uses Keystore. A missing key for an existing item is an error; the
  read leaves the stored entry intact. After reauthentication, remove the old
  item and write a fresh value. Do not log secrets or include the store in exports.
  Rebuild Android clients to bound requests to 30 seconds. Destroying the
  activity cancels queued work. A write or deletion already inside the
  system commit may finish after a timeout; check the entry before retrying.
  The single worker accepts up to 128 queued requests. Additional calls fail
  with a storage unavailable error until there is room. It releases its thread
  after 20 seconds of inactivity. The SDK's `tests/android-callbacks.php` checks
  storage errors, full queues, late commits and cancellation with a test provider.
- iOS and macOS use Keychain. Keep your bundle ID and signing configuration
  stable. Locked items and unavailable access groups can fail. The SDK avoids
  authentication dialogs and serializes requests off the UI thread. After a
  30-second timeout, check the value before retrying: Keychain can finish a
  write or deletion that already started. A failed read leaves the item intact.
  The SDK's `tests/apple-callbacks.php --package secure-storage` covers denied
  access, concurrent creation, invalid data, expiry and retries with test items.
- Linux uses libsecret and the default Secret Service collection on the session
  bus. Unlock the collection before running the app. There is no file fallback.
- Windows uses current-user DPAPI. `SURFACE_APP_ID` and the entry key determine
  the namespace under `%LOCALAPPDATA%\SurfacePHP`. The SDK derives the default
  ID from the project path and saves it in the portable build. Set a stable ID
  when building from different paths. Trust other programs running as the same user.

The 1.0 candidate keeps the 0.x PHP method signatures. Preserve application
identifiers and test upgrades with a disposable value: set it, restart, read
the exact value, delete it twice, then check that another restart returns `null`.
An empty string is a stored value. Avoid assuming that accounts, app IDs,
executables or device backups share a storage namespace.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
