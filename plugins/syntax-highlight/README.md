<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Syntax Highlighting" width="100%"></a>
</p>

<p align="center"><strong>Display highlighted source code without executing it.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/syntax-highlight"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/syntax-highlight?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/SyntaxHighlight.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add syntax-highlight` in the project. With Composer:

```sh
composer require surfacephp/syntax-highlight
```

Rebuild with a SurfacePHP SDK that supports `highlight`.

## Usage

Add a read-only PHP snippet to your component tree:

```php
use Surface\SyntaxHighlight\SyntaxHighlight;

$snippet = SyntaxHighlight::code('example', 'echo 42;', 'php');
```

<details>
<summary>API notes and limitations</summary>

The code is displayed as text, never executed. Unknown languages fall back to plain text.

</details>

## Platforms and migration

On Linux, Android, Windows, macOS and iOS the native feature is `highlight`.
Keep the same `code()` call for 1.0.0-rc.1. Supply the language explicitly.
If a client lacks the feature, rebuild it before using the component.
Use a new ID for a second snippet in the same tree. The SDK's
`tests/android-features.php` verifies distinct token colors in a PHP
fragment rendered offline.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
