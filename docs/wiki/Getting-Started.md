# Getting Started

## Install the CLI

Choose one installation method.

### curl

Use Bash on Linux x64 or macOS Apple Silicon, or [Git Bash](https://gitforwindows.org/) on Windows x64:

```sh
curl -fsSL https://surfacephp.com/install | bash
```

On Linux and macOS, add `~/.local/bin` to your `PATH` if needed.
On Windows, open a new PowerShell, Command Prompt or Git Bash window after
installation. The runtime requires the [Visual C++ x64 Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe).

### Composer

With PHP 8.4.1+, Composer and Bash (Git Bash on Windows), run:

```sh
composer global require surfacephp/surface
```

If `surface` is not found, add the directory printed by
`composer global config bin-dir --absolute` to your `PATH`.

### Verify the installation

Run `surface --version` after either method. On first use the command downloads
SurfacePHP for your platform, verifies the checksum and saves it locally.
PHP and the native engine are included.

To work in the local dashboard, run `surface studio`. See
[Surface Studio](Surface-Studio.md) for project import and remote builds.

## Create your first app

```sh
surface new hello
surface run hello
```

The starter app opens in a desktop window. Edit the PHP source inside `hello`
and save to reload it. To start with an existing PHP site instead, see
[Web Mode](Hybrid.md).

## Hello, SurfacePHP

A complete reactive native counter:

```php
use Surface\{App, Button, Column, Signal, Text};

$count = new Signal(0);
App::run(fn () => new Column('counter', [
    new Text('count', "Count: {$count->value}"),
    new Button('increment', 'Increment', fn () => $count->value++),
]), title: 'Counter', width: 720, height: 480);
```

## Package for Linux

Run this from the directory that contains `hello`:

```sh
surface build hello --platform linux --format appimage
```

For a Linux Native app that never uses `WebView`, run
`surface build hello hello-native --without-webview` to omit WebKitGTK and
JavaScriptCore from startup. The default build retains WebView support.
Web and Hybrid apps require their web runtime. Optional NSH features need
`SURFACE_SOURCE_ROOT` for a custom WebView-free runner.

Linux Native Mode uses hardware acceleration by default. On a local X11
server without DRI3, DRI2 or NVIDIA GLX, Surface uses Cairo to avoid loading
software GL drivers. Explicit GTK renderer settings take priority, and NSH
GPU views still initialize their renderer on demand. Use `surface run hello
--disable-gpu` for software rendering, or `surface build hello hello-cpu
--disable-gpu` to package that choice. This uses Cairo, skips GPU views and
shaders, and disables WebGL and accelerated WebView compositing. It does not
remove WebView from the bundle.

## Live reload

`surface run` watches source changes by default. Native applications
restart their embedded PHP runtime, web apps restart the local WebView
and PHP server, and Android rebuilds and reinstalls the application.
Use `surface run --no-reload` (Windows PowerShell: `-NoReload`) to run
once. Native desktop apps retain
JSON-compatible `Signal` values automatically, including direct changes
to `$signal->value`; persisted application data is retained on every
platform. Signals are matched by declaration and creation order, so edits
to an unrelated line do not reset them. Use `new Signal($value, key: 'name')`
for an explicit stable identity, or `key: false` to opt out. Objects,
incompatible declarations are not restored. Signals accept scalars, arrays,
objects and null; PHP resources are not valid signal values. Web and Android
reloads currently restart in-memory state.

On Linux the SDK uses inotify for source changes and checks the full tree
periodically. On filesystems without reliable change events, run
`SURFACE_WATCH_POLL=1 surface run hello` to force polling. The watcher
stays in the development SDK and is omitted from exported apps.

## Update SurfacePHP

```sh
surface update --check
surface update
```

To restore the previous version, run `surface update --rollback`.
`upgrade` is an alias for `update`.

## Build a standalone app on Linux

```sh
surface check hello
surface build hello
./hello.surface/surface
```

The generated app is plain PHP. Composer is optional; an installed
`vendor/` directory is included when bundling. `surface check` renders the
tree and dispatches up to two clicks to the first button, so only use it on
applications where those test actions are safe.

The bundle includes PHP and the engine. Your users don't need to install
SurfacePHP, PHP or Composer. They still need compatible system libraries and
graphics drivers. Review the files you include before distributing the app:
PHP source is not obfuscated or compiled.

Linux packaging supports `--format appimage`, `flatpak`, `pacman`, `deb`
and `rpm`. See [Linux packaging](../../docs/linux-packaging.md).

## Build a Windows installer

On Windows, `--installer` packs the app into one setup program:

```powershell
$env:SURFACE_APP_ID = 'dev.example.hello'
$env:SURFACE_APP_LABEL = 'Hello'
$env:SURFACE_APP_VERSION = '1.0.0'
$env:SURFACE_APP_PUBLISHER = 'Example'
surface build hello hello-setup.exe --platform windows --installer
```

It installs for the current user without administrator rights, adds the app to
the Start menu and to the installed apps in Windows Settings, and offers a
desktop shortcut. Running a newer setup updates the app. Uninstalling keeps the
app's saved data.

Choose `SURFACE_APP_ID` once and keep it: it names the installation folder, and
a setup with another ID installs a second app. Without it, the ID depends on the
project's path. The version defaults to `0.1.0`.

Setup checks for the Visual C++ x64 runtime that PHP needs and links to
Microsoft's download when it is missing. For unattended installation use
`hello-setup.exe --silent`, optionally with `--desktop-shortcut`. The exit code
is 0 for success and 1 for failure. Uninstall with `uninstall.exe --silent` in
the installation folder.

## Android

To preview your app on a phone, use [Surface Go](Surface-Go.md).
To build an APK on Linux, you need a SurfacePHP installation with the
Android template, Android SDK 36 build tools and a JDK:

```sh
SURFACE_ANDROID_APP_ID=dev.example.hello \
SURFACE_ANDROID_LABEL='Hello' \
surface build hello ./hello.apk --platform android
```

### Sign an Android release

The development APK uses a debug key. For a release, use JDK 17 and an
existing upload keystore **outside the project**. Keep a secure backup of
the key. Increase the version code for each upload.

```bash
export SURFACE_ANDROID_APP_ID=dev.example.hello SURFACE_ANDROID_LABEL=Hello
export SURFACE_ANDROID_VERSION_NAME=1.0.0 SURFACE_ANDROID_VERSION_CODE=1
export SURFACE_ANDROID_KEYSTORE="$HOME/keys/upload.jks" SURFACE_ANDROID_KEY_ALIAS=upload
read -rs -p 'Keystore password: ' SURFACE_ANDROID_STORE_PASSWORD
export SURFACE_ANDROID_STORE_PASSWORD
surface build hello --platform android --release
surface build hello ./hello-release.apk --platform android --release --format apk
unset SURFACE_ANDROID_STORE_PASSWORD SURFACE_ANDROID_KEY_PASSWORD
```

The first command creates `hello.aab` for Google Play. The second creates
a signed APK for direct installation. The default signing key password is
the keystore password; set `SURFACE_ANDROID_KEY_PASSWORD` if it differs.
Use masked secrets in CI. Never put passwords in project files.

Release builds target Android API 36. AAB builds download Google bundletool
1.18.3 on first use and verify its SHA-256. For offline builds point
`SURFACE_BUNDLETOOL` at the same `bundletool-all-1.18.3.jar`.
Signing and bundle validation do not check Play policy or device compatibility.

### Sign native desktop and iOS builds

Run each command on its corresponding SDK host. Keep signing material outside
the project directory.

- Windows: set `SURFACE_WINDOWS_CERT_THUMBPRINT` to the 40-digit hexadecimal
  thumbprint of a trusted code signing certificate with a private key in
  `Cert:\CurrentUser\My`. Optionally set `SURFACE_WINDOWS_TIMESTAMP_URL`.
  `surface build hello hello-release --platform windows --release` signs
  `app.exe`. Distribute the whole output directory; the signature covers the
  launcher only. With `--installer` the setup program is signed as well, and
  its signature covers everything in it.
- On macOS, export `SURFACE_APP_VERSION=1.0.0` and `SURFACE_APP_BUILD=1`
  for both Apple targets. For desktop, set `SURFACE_MACOS_APP_ID` and
  `SURFACE_MACOS_SIGN_IDENTITY` (full `Developer ID Application: …` name).
  `surface build hello Hello.app --platform macos --release` signs the bundle
  with hardened runtime. Notarization is a separate step.
- For iOS, set `SURFACE_APPLE_APP_ID`, `APPLE_SIGN_IDENTITY`,
  `APPLE_PROVISIONING_PROFILE` and `APPLE_ENTITLEMENTS`. Use a device identity
  and matching profile and entitlements files. `surface build hello --platform ios --release`
  writes `hello/dist/ios/aarch64-apple-ios/SurfacePHP.ipa`. Device installation
  and App Store validation require the appropriate Apple provisioning.

## Examples

To try the [examples](https://github.com/SurfacePHP/surface/tree/main/examples),
run these commands from the root of a SurfacePHP checkout:

```sh
surface run examples/todo
surface run examples/controls
surface run examples/finance
```

Todo demonstrates state, keyed lists, form inputs and persistent local
storage using the PHP `Storage` API. The same Todo project has passed
NSH interaction tests on Linux and Android x86_64.
Controls demonstrates navigation, sliders,
progress, text sizing and disabled buttons.
Ledger demonstrates a responsive finance dashboard, local persistence,
native Canvas charts and Android plugin integration through Surface Go.

## Web Mode

Existing PHP websites can run locally in a system WebView:

```sh
surface init --web /path/to/project
surface build /path/to/project
```

Linux Web Mode is verified with Laravel Blade, Symfony Twig and a plain
PHP JavaScript fixture. See [Web Mode](../../docs/web-mode.md).
