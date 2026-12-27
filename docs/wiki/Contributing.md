# Contributing

This guide is for people changing SurfacePHP itself. To build an app with
SurfacePHP, follow [Getting started](Getting-Started.md).

## Pick a change

Check [open issues](https://github.com/SurfacePHP/surface/issues) for existing
work. For a bug, include the output of `surface --version`, your operating
system, a minimal PHP example, and what you expected to happen.

## Set up a checkout

Fork [SurfacePHP on GitHub](https://github.com/SurfacePHP/surface/fork),
then clone your fork and create a branch:

```sh
git clone https://github.com/YOUR-USERNAME/surface.git
cd surface
git switch -c fix/short-description
```

For PHP changes, install PHP 8.4.1+ and Composer, then run:

```sh
composer install
composer check
```

`composer check` runs linting, formatting checks, static analysis, contract
checks and PHPUnit. For a PHP-only fix, start here. The native build is
only needed when you need to exercise the engine.

The official plugins and Surface Go are pinned Git submodules. If your change
touches those integrations, run `git submodule update --init --recursive`.
Some repositories may require separate access.

## Build and test the SDK

For Linux, install Rust, a C compiler and the native libraries listed in
[Engine development](Development.md). Then build a local SDK:

```sh
bash scripts/build-linux-runtime.sh
bash scripts/build-linux-sdk.sh
bash tests/cli.sh dist/surface-sdk-release/surface
dist/surface-sdk-release/surface run examples/todo
```

Use the executable in `dist/` to test your changes instead of your global
`surface` command. Run `php tests/gui.php` in a Wayland session to test
actual keyboard and mouse input. For GPU changes, run `bash tests/run-gpu.sh`.
The Linux build applies the NSH frame-clock patch in `.surface/` rather than
modifying Cargo's upstream checkout.

Platform build guides: [Android](../../platform/android/README.md) ·
[macOS](../../platform/macos/README.md) · [iOS](../../platform/apple/README.md) ·
[Windows](../../platform/windows/README.md). For Android template changes,
export a source-built dual-ABI APK with `bash scripts/build-android-sdk.sh path/to/app.apk`.

### Verify release signatures

Run these from the checkout using a freshly staged SDK on each host:

- Linux: `bash tests/linux-release.sh dist/surface-sdk-release/surface deb`
  (or `pacman` on Arch). The test uses an isolated GnuPG keyring and checks
  that modifying the package invalidates its signature.
- Android: `bash tests/android-release.sh dist/surface-sdk-release/surface`
  with the Android builder installed. This generates a temporary upload key.
- Windows: `./tests/windows-release.ps1 dist/surface-sdk-windows-x64-release`.
  Use a trusted test certificate locally. Disposable GitHub-hosted Windows
  runners generate and remove a temporary certificate.
- macOS: `bash tests/apple-release.sh "dist/surface-sdk-macos-$(uname -m)" smoke`
  checks missing credentials and ad hoc signing. With the signing settings
  from [Getting Started](Getting-Started.md), replace `smoke` with `macos`
  for Developer ID or `ios` for the device IPA. Use dedicated test identities
  and matching app identifiers. The simulator archive test only checks
  structure and signature preservation.

## Submit a pull request

Keep the diff focused. Include a regression test for a bug fix and update
the relevant guide if a command or public API changes. Push your branch
to your fork and [open a pull request](https://github.com/SurfacePHP/surface/compare).
Describe the change, link the issue, and list the commands and platforms you
tested. Include a screenshot for visible UI changes.

## Release packaging for maintainers

Run the desktop and Apple workflows with separate native plugin builds enabled.
Download `linux-sdk`, `windows-sdk` and `macos-native-smoke` into separate
directories under `artifacts/`, preserving each `release/` subdirectory.
Use a new output directory and enable `private_plugins` on both desktop
workflows. Publish the native libraries alongside the archives. Assembly requires the Android template,
executable launchers and the same Studio revision on all three platforms.

```sh
php scripts/assemble-sdk-release.php "$(php scripts/build.php)" artifacts dist/release
```

Publish the contents of `dist/release` together: `install.sh`, the platform
ZIPs, `install-<target>.txt` manifests and `release-index.json`. Each manifest
contains the version and SHA-256 checksum. The updater reads the index from
GitHub's latest release. Use `SURFACE_RELEASE_INDEX` to test a local index
before publishing.

GitHub excludes prereleases from `latest`. For a beta, set `SURFACE_RELEASE_BASE`
to the tagged release download directory when installing, or set
`SURFACE_RELEASE_INDEX` to its `release-index.json` and pass the exact beta
version to `surface upgrade`. An index pinned to one tag only lists that tag.
Use a maintained index for subsequent beta updates. Stable installations
skip prereleases by default.

Studio ships inside each desktop SDK ZIP. Clone the separate `SurfacePHP/studio`
repository at the commit in `scripts/studio-revision` into a fresh `apps/studio`.
From that directory apply the RC.3 SDK integration before building:

```sh
git -c core.autocrlf=false apply ../../scripts/studio-formats.patch
python3 -B ../../tests/studio-checkout.py .
```

Use LF line endings for the checkout. Leave existing Studio installations alone.
Run `composer install --no-dev`, `bun install --frozen-lockfile` and
`bun run verify` there (Bun 1.5+). Public CI uses anonymous downloads only. `--sdk-only` is for
smoke tests; release assembly rejects ZIPs missing Studio.
Run `surface studio` offline and close it before `surface upgrade` or rollback.

For a Linux SDK with the Android template and separate plugin assets, run
`bash scripts/build-plugins.sh linux arm64-v8a x86_64` before staging the SDK.
Both Android ABIs need Device. Desktop builds warn about mobile-only plugins;
their native operations remain unavailable on desktop.
