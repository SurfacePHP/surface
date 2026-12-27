<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Contacts" width="100%"></a>
</p>

<p align="center"><strong>Let the user choose a phone number or create a contact without reading their address book.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/contacts"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/contacts?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Contacts.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

Run `surface plugin add contacts` in a local 1.0.0-rc.1 project. With Composer:

```sh
composer require surfacephp/contacts
```

Rebuild your Android app (API 33+).

The iOS development backend presents the system phone-number picker or
new-contact editor. Set `SURFACE_APPLE_NSContactsUsageDescription` for your app.

## Usage

Open the system contact editor with a name and number filled in:

```php
use Surface\Contacts\Contacts;

Contacts::add('Alex Chen', '+12025550142', waitForResult: true)->then(
    static fn (string $result) => print $result,
    static fn (Throwable $e) => error_log('Cannot open the contact editor'),
);
```

<details>
<summary>API notes and limitations</summary>

Phone contact picker and system contact editor. pick returns name and phone or null on cancellation. add returns true on handoff only. No bulk contact permission required.

- `Contacts::pick()`
- `Contacts::add(string $name, string $phone, string $email = '', bool $waitForResult = false)`

Pass `waitForResult: true` to wait for the editor to return. `saved` means
the editor returned `RESULT_OK`. `unconfirmed` covers cancellation and
editors that do not report saves. Neither result requires reading the address book.

In 1.0.0-rc.1 Android waits up to 240 seconds for the picker or editor
and 25 seconds for the selected contact provider. Invalid provider URIs,
unreadable phone numbers and timeouts reject the request. A timeout cannot
confirm whether an editor saved the contact; check before trying again.
The SDK's `tests/android-intents.php` saves and selects a synthetic contact.

On iOS, a dismissed picker or a switch to the background returns `null`.
The picker rejects an unreadable phone number. The editor returns `saved`
when it supplies a contact and `unconfirmed` on cancellation or background
interruption. A 240-second deadline rejects a pending request. An open
draft stays editable; check the contact before retrying. The SDK's
`tests/apple-callbacks.php --package contacts` exercises these callbacks
using synthetic contacts.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)


## Desktop support

Linux, Windows and macOS: pick reads the first phone number from a user-selected UTF-8 vCard (1 MiB maximum). add opens a temporary vCard in the default handler. Saving is unconfirmed. Requires Zenity on Linux. Temporary exports may remain after early app exit.

Migration to 1.0.0-rc.1: Linux cancellation returns `null` even if GTK writes
diagnostics. Handle a missing dialog, five-minute timeout, invalid card or
absent phone number in your error callback. The PHP signatures are unchanged.
See `tests/linux-actions.php` in the SDK for a synthetic vCard round trip.
