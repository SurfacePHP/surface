<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Charts" width="100%"></a>
</p>

<p align="center"><strong>Turn PHP arrays into native bar and line charts.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/charts"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/charts?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Charts.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add charts` in the project. With Composer:

```sh
composer require surfacephp/charts
```

Rebuild with a SurfacePHP SDK that supports `charts`.

## Usage

Add a bar chart to your component tree. Each row supplies a label and a number.

```php
use Surface\Charts\Charts;

$sales = Charts::bar('sales', [
    ['month' => 'Jan', 'total' => 12],
    ['month' => 'Feb', 'total' => 21],
    ['month' => 'Mar', 'total' => 16],
], 'month', 'total');
```

<details>
<summary>API notes and limitations</summary>

Rows are JSON objects. Use numeric measures. Charts::plot accepts custom NSH plot children for more complex charts.

</details>

## Platforms and migration

On Linux, Android, Windows, macOS and iOS use a native host built with
`charts`. No network or data-provider permission is needed. For 1.0.0-rc.1,
keep `bar()` and `line()` calls and pass `plot()` a list of mark components.
An associative outer array or a list used as a row throws
`InvalidArgumentException`. Supply a nonzero height and matching column keys.
The SDK's `tests/android-features.php` checks the rendered heights for
values 2, 8 and 4 and the line plot below them.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
