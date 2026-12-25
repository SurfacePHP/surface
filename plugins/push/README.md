<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Push Notifications" width="100%"></a>
</p>

<p align="center"><strong>Check for a push provider and handle remote notification events.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/push"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/push?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Push.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

For a local 1.0.0-rc.1 SDK run `surface plugin add push`. With Composer,
use the command below. Rebuild the application after installing the package.

On Linux, Windows or macOS, configure an HTTPS ntfy host (e.g.
`SURFACE_NTFY_SERVER=https://push.example.org`), `SURFACE_NTFY_TOPIC` and
optionally a read-only `SURFACE_NTFY_TOKEN` at runtime. Use a private topic
per installation with server access controls. Register after consent. The
returned token is the topic, not the secret. `nextEvent` receives the ntfy
JSON as payload. This subscription reconnects while the process runs;
it does not wake a closed app, show banners or forward notification taps.
Do not log the token or payload.

An explicit TLS port is supported. For a private server, set
`SURFACE_NTFY_CA_FILE` to the absolute path of its PEM root certificate
(one root, up to 64 KiB). This limits this connection to the supplied root.
The hostname must match the certificate. Credentials, paths, queries and
redirects are not accepted in the server URL. Keep credentials outside the
project and set environment variables at runtime.

```sh
composer require surfacephp/push
```

Rebuild with a SurfacePHP SDK that supports `push`.

## Usage

Check availability before registration. Delivery requires a configured native provider.

```php
use Surface\Push\Push;

Push::available(static function ($available, ?string $error): void {
    if (!$available || $error !== null) {
        echo $error ?? 'Unavailable';
        return;
    }
    Push::register(static function ($token, ?string $error): void {
        if ($error !== null) {
            echo 'Registration failed. Retry when connected.';
            return;
        }
        Push::nextEvent(static function ($event, ?string $error): void {
            echo $error ?? $event['type'];
        });
    });
});
```

Call this from a button after consent in a Native app. The first event on
registration is `token` or `registrationFailed`. Call `nextEvent()` again
after each event; only one read may be pending. A `notification` contains
`id`, `threadId` and `payload`. An app should store processed IDs if it
needs durable deduplication across restarts.

<details>
<summary>API notes and limitations</summary>

The preview SDK does not include an FCM or APNs provider.

On Android install a push provider. For APNs on iOS use a signed application
with the push entitlement. If a background event includes a `completionId`,
call `completeBackground()` once before its 20-second deadline. Presentation
preferences are process-wide with optional per-thread overrides. Closing
delivered notifications by thread requires platform support.

Asynchronous calls return a request ID. The callback receives the result and a nullable error string.

</details>

## Migration

The 1.0.0-rc.1 desktop host waits up to 10 seconds for the subscription's
`open` event. A failed first registration now stops and reports an error;
call `register()` again to retry. An established subscription reconnects
automatically with `since` set to the last message ID. It suppresses the
last 256 IDs, ignores other topics and reconnects on lines over 64 KiB.
The local regression test `tests/linux-push.php` in the SDK source uses a
temporary HTTPS service without an external account.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
