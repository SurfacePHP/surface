<p align="center">
  <a href="https://github.com/SurfacePHP/surface"><img src="docs/banner.svg" alt="SurfacePHP Plugin Skeleton" width="100%"></a>
</p>

<p align="center"><strong>Create and validate SurfacePHP plugins for Android and NSH.</strong></p>

<p align="center">
  <a href="#quick-start">Quick start</a> ·
  <a href="#maintenance">Maintenance</a> ·
  <a href="https://github.com/SurfacePHP/surface/blob/main/docs/plugins.md">Plugin guide</a> ·
  <a href="LICENSE">MIT</a> ·
  <a href="#sponsors">Sponsors</a>
</p>

## Quick start

From a recursive [SurfacePHP checkout](https://github.com/SurfacePHP/surface), use Python 3.9+, Composer 2 and PHP 8.4.1+.

```sh
composer plugin:new -- example-device --android
composer plugin:new -- example-widget --feature editor
composer plugin:check
```

`new` refuses existing directories. Use `--directory` to change the parent.
For an NSH feature, adapt the example component to the actual NSH export
or replace it with typed `Nsh::call()` methods. For Android, replace the
working ping operation with your bridge implementation. Dependencies and
permissions belong in Composer metadata. Test the resulting package in
an app before committing its repository and adding it as a submodule.

## Maintenance

For a pure PHP package, set `extra.surfacephp` to `{"phpOnly": true}`.
Keep the same PSR-4 layout and entry class as a native plugin. This mode
does not register a native library or select runtime features.

```sh
composer plugin:adopt -- plugins/*
composer plugin:sync -- plugins/* --sdk '^1.0'
```

<details>
<summary>What changes with --write?</summary>

`adopt` previews migration of existing packages. Add `--write` to fill
missing or wildcard PHP/SDK requirements and append missing ignore rules.
It checks all input packages before writing. Existing bounded constraints,
platform metadata, scripts, documentation and implementations are preserved.

`check` validates the shared package contract, Composer metadata, native
entry filenames and PHP syntax. It does not run platform integration tests.
`sync` previews SDK constraints. Add `--write` to update only that requirement
via Composer, without installing dependencies, running scripts or replacing
source files. Review changes and update lock files in consuming apps separately.

</details>

## Sponsors

**Fully funded by [Layeron](https://layeron.dev).** · [Open Collective](https://opencollective.com/surfacephp) · [Become a sponsor](https://github.com/SurfacePHP/surface#sponsors)
