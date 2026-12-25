<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Notifications" width="100%"></a>
</p>

<p align="center"><strong>Post an immediate local notification through the operating system.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/notifications"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/notifications?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Notifications.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add notifications` in the project. With Composer:

```sh
composer require surfacephp/notifications
```

Rebuild your app. [Platform support](https://github.com/SurfacePHP/surface/blob/main/docs/plugin-platforms.md)

## Usage

On Android, a denied permission resolves to `false`:

```php
use Surface\Notifications\Notifications;

Notifications::show('Export complete', 'Your PDF is ready.')->then(
    fn (bool $posted) => print $posted ? 'Submitted' : 'Not posted',
);
```

<details>
<summary>API notes and limitations</summary>

Call the operation from an explicit foreground user action. On Android 13+
the plugin requests `POST_NOTIFICATIONS` through the system dialog if necessary. Notifications use
the **Local notifications** channel. Cancellation and permission denial
resolve to `false`. Disabled notifications and operational errors reject the request.

A successful result is `true`, meaning the notification was submitted to
Android. Delivery visibility depends on system notification settings.
There is no remote push, scheduled delivery, or background service.

</details>

## Platforms and migration

Rebuild Android clients for the 1.0.0-rc.1 permission deadline of 120 seconds.
Handle a timeout via the error callback before issuing another request.
On Linux install `notify-send` and run a desktop notification service in
the user session. Windows uses toast notifications. macOS and iOS require
notification authorization. Use a non-blank title. The 120-second deadline
covers both authorization and submission. A late grant cannot submit an
expired request. If submission already started, check delivery before retrying.
OS focus modes may suppress the banner.
The SDK's `tests/android-actions.php` checks denial, retry and the exact
title and message in the notification shade.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
