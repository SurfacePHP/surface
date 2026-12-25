<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Biometrics" width="100%"></a>
</p>

<p align="center"><strong>Ask the system to verify the user before unlocking a private screen.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/biometrics"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/biometrics?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Biometrics.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

```sh
composer require surfacephp/biometrics
```

For an offline 1.0 candidate kit use `surface plugin add biometrics`.
Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

## Usage

From an Unlock button, distinguish cancellation from a failed request:

```php
use Surface\Biometrics\Biometrics;

Biometrics::authenticate('Unlock notes')->then(
    fn (bool $ok) => print $ok ? 'Verified' : 'Cancelled',
    fn (Throwable $error) => error_log($error->getMessage()),
);
```

<details>
<summary>API notes and limitations</summary>

Both methods return `Surface\NativeRequest`. Use `then()` in an app event loop,
or `poll()` followed by `result()` once the request completes.

| Method | Operation | Successful result |
| --- | --- | --- |
| `isAvailable()` | `isAvailable` | Boolean indicating strong biometric authentication can currently be used |
| `authenticate(string $title = 'Authenticate')` | `authenticate` | `true` upon system authentication success, `false` on cancellation |

Android 13+ is supported. The app declares `android.permission.USE_BIOMETRIC`
and uses the Android platform biometric prompt with strong biometrics only.
No PIN, password or weak biometric fallback is offered. Unrecognized attempts
can be retried in the system prompt; cancellation resolves to `false`, while
terminal failures, lockout and unavailable biometrics resolve as errors. Only one authentication can be
pending. Pending requests do not survive app process death. No biometric data
is collected or returned, and no cryptographic key operation or server identity
verification is provided.

### Development

Run `composer test` after installing dependencies. Java sources compile against
Android SDK 36 and the SurfacePHP Android `SurfacePlugin` interface.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Platform setup and migration

Rebuild Android clients to cancel an open prompt when the activity stops.
Cancellation resolves to `false`; a late event from that prompt cannot unlock
the screen on resume. The prompt times out after 60 seconds. If the system
biometric service is unavailable, `isAvailable()` returns `false`. After
lockout wait for the system to allow authentication again before retrying.
Apple provider failures during prompt setup or cleanup reject the request.
Keep the protected screen locked on every error and on `false`.
On iOS set `SURFACE_APPLE_FACE_ID_REASON`
to a user-facing explanation before building. iOS and macOS use LocalAuthentication
with a biometric-only policy. Rebuild Apple clients to enforce one prompt at a
time and a 60-second timeout. Cancellation returns `false`; a timeout rejects
and invalidates the old prompt. Entering the background on iOS or closing
the macOS host cancels authentication. Start a new request from the foreground.
Check availability again after the user enrolls
a finger, changes settings or returns from the background.

Linux requires fprintd, Zenity and an enrolled finger. Windows requires the Windows
Biometric Service and a fingerprint reader allowing system pool access. Show a
touch-reader prompt in your UI before `authenticate()` on Windows. Linux and
Windows allow 30 seconds for the reader. A mismatch or cancellation returns
`false`; timeout and provider failures report errors. Reader strength varies.
Use separate server-side authorization for sensitive actions.

When upgrading from 0.x, supply a nonblank title with no NUL bytes; invalid
titles now throw `InvalidArgumentException` before the prompt opens. The default
`Authenticate` remains valid. Handle availability and authentication separately:
a missing provider must never unlock the screen.
