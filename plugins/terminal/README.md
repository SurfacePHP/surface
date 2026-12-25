<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Terminal" width="100%"></a>
</p>

<p align="center"><strong>Display terminal output and handle keyboard input in a native view.</strong></p>

<p align="center">
  <a href="https://packagist.org/packages/surfacephp/terminal"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/terminal?style=flat-square&amp;logo=packagist"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#usage">Usage</a> ·
  <a href="src/Terminal.php">PHP API</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Installation

With the offline SDK, run `surface plugin add terminal` in the project. With Composer:

```sh
composer require surfacephp/terminal
```

Rebuild with a SurfacePHP SDK that supports `terminal`.

## Usage

Add this view to your component tree. It does not start a shell.

```php
use Surface\Terminal\Terminal;

$console = Terminal::view('console');
```

<details>
<summary>API notes and limitations</summary>

Write output with Terminal::write after mounting. Connect onData to your own input handler. This view does not spawn a shell.

</details>

## Platforms and migration

Use a native host built with `terminal` on Linux, Android, Windows, macOS
or iOS. In 1.0.0-rc.1 keep the same view ID and wait for the view to mount.
The `onResize` payload reports `cols` and `rows`. `onData` supplies the
input string in `data`. Echoing input is up to your application.
`text()` includes blank rows and scrollback; `reset()` clears both.
Ref callbacks take a result and an error. Stop writing after the view
is removed and handle any pending error. The SDK's
`tests/runtime/android-features/app.php` shows keyboard focus, input and
an output reset without starting a process.

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
