<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Code Editor" width="100%"></a>
</p>

<p align="center"><strong>Edit source code or compare two revisions in a native view.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/editor"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/editor?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Editor.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add editor` in the project. With Composer:

```sh
composer require surfacephp/editor
```

Rebuild with a SurfacePHP SDK that supports `editor`.

## Usage

Show the difference between two PHP snippets:

```php
use Surface\Editor\Editor;

$diff = Editor::diff('revision', 'echo 40;', 'echo 42;');
```

<details>
<summary>API notes and limitations</summary>

Use the `text` argument for initial content and the change callback for edits.
`Editor::diff()` compares two strings.

</details>

## Platforms and migration

Linux, Android, Windows, macOS and iOS use the native `editor` feature.
Keep a stable view ID on upgrade to 1.0.0-rc.1. After mounting, update the
buffer with `setValue()` and read it with `value()`. A ref callback accepts
the result and a nullable error; handle that error if a view was removed.
Save unsaved changes before leaving the screen. The SDK example
`tests/runtime/android-features/app.php` exercises both refs, keyboard input
and a side-by-side diff.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
