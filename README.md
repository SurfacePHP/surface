<p align="center">
  <img src="resources/branding/logo-banner.png" alt="SurfacePHP" width="100%">
</p>

<p align="center">
  <strong>Build desktop and mobile apps in plain PHP or with your favorite framework.</strong>
</p>

<p align="center">
  <a href="https://github.com/SurfacePHP/surface/releases"><img alt="Preview builds" src="https://img.shields.io/badge/releases-preview-444950?style=flat-square&amp;logo=github"></a>
  <a href="https://packagist.org/packages/surfacephp/surface"><img alt="Packagist downloads" src="https://img.shields.io/packagist/dt/surfacephp/surface?style=flat-square&amp;logo=packagist"></a>
  <img alt="PHP 8.4.1+" src="https://img.shields.io/badge/PHP-8.4.1%2B-777BB4?style=flat-square&amp;logo=php&amp;logoColor=white">
  <a href="docs/plugins.md"><img alt="84 plugins in the SDK catalog" src="https://img.shields.io/badge/SDK_plugins-84-14765e?style=flat-square"></a>
  <a href="LICENSE"><img alt="MIT license" src="https://img.shields.io/badge/license-MIT-444950?style=flat-square"></a>
  <a href="#sponsors"><img alt="Sponsor: Layeron" src="https://img.shields.io/badge/Sponsor-Layeron-25272b?style=flat-square&amp;logo=githubsponsors&amp;logoColor=ff91c1"></a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="https://surfacephp.com/wiki/Getting-Started">Quick start</a> ·
  <a href="#surface-studio">Studio</a> ·
  <a href="#surface-go">Surface Go</a> ·
  <a href="#sponsors">Sponsors</a> ·
  <a href="https://surfacephp.com/wiki/Home">Documentation</a> ·
  <a href="docs/wiki/Roadmap.md">Roadmap</a>
</p>

## Installation

Choose one installation method:

**curl** (Bash on Linux or macOS, Git Bash on Windows)

```sh
curl -fsSL https://surfacephp.com/install | bash
```

**Composer** (PHP 8.4.1+ and Bash)

```sh
composer global require surfacephp/surface
```

On Windows, open a new terminal. Run `surface --version` to verify the
installation. See the [installation guide](https://surfacephp.com/wiki/Getting-Started#install-the-cli).

## Surface Studio

The [desktop SDK](https://github.com/SurfacePHP/surface/releases/latest) includes Studio.
Install optional plugins with Composer in your project. See the [Studio repository](https://github.com/SurfacePHP/studio)
for source code and [Linux packages](platform/linux/sdk/README.md) for installation options.

Run `surface studio` to open the local dashboard at `http://127.0.0.1:8731/`.
Studio comes with the desktop SDK and works offline. Use `--no-open` to
skip browser launch. Stop Studio before running `surface upgrade` to update
both together. `surface upgrade --rollback` restores the previous SDK and Studio.

Create or import a project, run it locally, and download a desktop ZIP.
For a different operating system, select **Builds → GitHub Actions**.
The [Studio guide](docs/wiki/Surface-Studio.md) covers the workflow, signing
requirements, agent access and platform limitations.

## Plugin catalog

The [1.0 offline kit](docs/release-1.0.0.md) includes 84 plugins and a
separate Dev Client package. In a project managed by that SDK, run
`surface plugin list` to see pinned versions. Try `surface plugin add csv geo`
and load `vendor/autoload.php` in your app. See the [50 additions and examples](packages/README.md)
and [migration guide](docs/migration-1.0.md). The published SDK may have a
different catalog.

For a native desktop example, run `surface run examples/nsh-shortcut` from
this checkout or an extracted kit. Focus the field, press a shortcut and
use Backspace to clear it. The [compatibility guide](docs/compatibility.md)
explains how to match an SDK, runtime and catalog. Maintainers can
[verify the build and replay its archives](docs/verifying-builds.md).

## Mobile plugins

Install plugins with Composer. Check native dependencies and required settings
before compiling, without starting a simulator or downloading native libraries:

```sh
surface check . --platform android
surface check . --platform ios
```

Build an APK on Linux x64 with Android SDK 36 and a JDK:

```sh
export SURFACE_ANDROID_APP_ID=dev.example.demo SURFACE_ANDROID_LABEL=Demo
surface build . ../demo.apk --platform android
```

Plugins with Maven dependencies also require Gradle 8.14.5. Local JAR, AAR
and DEX files use the bundled NSH library tool.

On Apple silicon with Xcode, PHP 8.4+, Composer and Rust installed:

```sh
rustup target add aarch64-apple-ios-sim
surface build . --platform ios
```

The first build downloads and verifies PHP sources, then caches the iOS
runtime build. The command prints the simulator `.app` path under `dist/ios`.
For devices see [signing and targets](platform/apple/README.md).

![PHP projects to desktop and mobile through SurfacePHP](resources/branding/modes.png)

## Surface Go

[Download Android APK](https://github.com/SurfacePHP/go/releases) · [Pair your device](docs/wiki/Surface-Go.md)

Need your own application ID or native dependencies? [Build a Dev Client](docs/dev-client.md)
with `surface build --dev`, then run `surface dev` for live PHP changes.

![Preview native PHP apps on Android with live reload](resources/branding/preview.png)

## Sponsors

<p align="center">
  <a href="https://layeron.dev">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="resources/branding/layeron-white.svg">
      <img src="resources/branding/layeron-black.svg" width="96" alt="Layeron">
    </picture>
  </a><br>
  <strong>Fully funded by <a href="https://layeron.dev">Layeron</a>.</strong>
</p>

<p align="center">
  <a href="https://opencollective.com/surfacephp">Open Collective</a> ·
  <a href="https://github.com/SurfacePHP/surface/issues/new?title=Sponsorship%20inquiry&amp;body=I%27d%20like%20to%20sponsor%20SurfacePHP.%20How%20can%20we%20get%20started%3F">Become a sponsor</a>
</p>
