<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Rich Text Editor" width="100%"></a>
</p>

<p align="center"><strong>Edit a structured document in a native rich text view.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/rich-editor"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/rich-editor?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/RichEditor.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add rich-editor` in the project. With Composer:

```sh
composer require surfacephp/rich-editor
```

Rebuild with a SurfacePHP SDK that supports `rich-editor`.

## Usage

Mount the editor and inspect changes as the user types:

```php
use Surface\RichEditor\RichEditor;

$editor = RichEditor::view('article', onChange: static function ($change): void {
    print_r($change);
});
```

<details>
<summary>API notes and limitations</summary>

Use a document array for initial content. Read the current document with RichEditor::document after mounting.

</details>

## Platforms and migration

Linux, Android, Windows, macOS and iOS use the native `rich-editor` feature.
Keep the view ID stable across updates in 1.0.0-rc.1. Treat `onChange` as
a revision notification. Call `document()` for the current structured
content. Wait for `insertText()` to complete before reading the document;
both callbacks take a result and an error. Handle an unavailable ref when
the view is unmounted. The SDK's `tests/runtime/android-features/app.php`
inserts text, accepts keyboard input and checks the resulting paragraph.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
