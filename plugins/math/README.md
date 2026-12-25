<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Math" width="100%"></a>
</p>

<p align="center"><strong>Render TeX equations on their own or inside Markdown.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/math"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/math?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Math.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add math` in the project. With Composer:

```sh
composer require surfacephp/math
```

Rebuild with a SurfacePHP SDK that supports `math`.

## Usage

Pass TeX without surrounding dollar signs:

```php
use Surface\Math\Math;

$equation = Math::formula('distance', 'd = \\sqrt{x^2 + y^2}');
```

<details>
<summary>API notes and limitations</summary>

Pass a TeX expression without delimiters. Math::markdown accepts mixed Markdown and formulas.

</details>

## Platforms and migration

Use a native host with `math` on Linux, Android, Windows, macOS or iOS.
Both methods keep their signatures in 1.0.0-rc.1. Use single-quoted PHP
strings to preserve TeX backslashes and give equations room for fractions
and superscripts. The renderer supports a subset of TeX; check unfamiliar
commands before relying on their output. If the feature is absent, rebuild
the client. The SDK's `tests/runtime/android-features/app.php` displays a
fraction and a separate Markdown caption on the Plots page.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
