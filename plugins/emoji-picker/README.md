<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Emoji Picker" width="100%"></a>
</p>

<p align="center"><strong>Let users search for an emoji and select it in a native picker.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/emoji-picker"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/emoji-picker?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/EmojiPicker.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add emoji-picker` in the project. With Composer:

```sh
composer require surfacephp/emoji-picker
```

Rebuild with a SurfacePHP SDK that supports `emoji-picker`.

## Usage

Add the picker to your component tree and inspect the selection payload:

```php
use Surface\EmojiPicker\EmojiPicker;

$picker = EmojiPicker::view('reaction', onSelect: static function ($selection): void {
    print_r($selection);
});
```

<details>
<summary>API notes and limitations</summary>

The select handler receives the native selection payload. Set searchable to false to hide search.

</details>

## Platforms and migration

On Linux, Android, Windows, macOS and iOS rebuild the native host with
`emoji-picker`. Keep the same handlers in 1.0.0-rc.1. Read the selected
string from `$selection['emoji']`; it can contain several Unicode code
points. On cancellation leave the previous selection unchanged. Rendering
depends on the system emoji font. If the view is missing, check the host's
feature list. The SDK's `tests/android-features.php` taps the first cell
and verifies the Unicode value sent to PHP.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
