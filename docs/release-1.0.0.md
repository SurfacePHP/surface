# SurfacePHP 1.0.0 release notes

Check `versions.json` before installing. A kit marked `integration` is a
disposable CI test identified by commit SHA. For 1.0.0 Stable, start
with `START-HERE.md` in the kit. Use a new SDK prefix and keep the kit at
its original path.

## Support for 1.x

We plan to support the 1.x branch for twelve months from the 1.0.0 release.
The first six months include new features, improvements, bug fixes and
security updates. The next six months focus on maintenance, bug fixes
and security patches.

## Changes since 0.6.1

- The SDK uses [NSH 0.12.0](wiki/Native-API.md#moving-from-nsh-0111-to-0120).
  It includes upstream changes to text layout, virtual lists, GPU scheduling,
  interrupted animations and accessibility. Native release builds use full
  link-time optimization and optimize selected dependencies for size.
  Recheck performance and package size on each target after rebuilding.
- Install an offline SDK with Studio, create or import a project, add a
  plugin by Composer name, check the app, reload edits and export a
  standalone desktop ZIP. The Linux kit includes `examples/device-linux-x64.zip`.
- Use `surface plugin list`, `add`, `remove` and `sync` with the local
  Composer catalog. The installer checks selected archives and protects
  previously managed project files. Native libraries are selected per app.
- Build Android Native and Web apps from the installed SDK on Linux.
  Test Surface Go and the two Dev Client variants independently. Preview
  handles worker restarts, reconnection and incompatible protocol errors.
- `Files::pickMany()`, `Haptics::pattern()`, `Share::chooseText()` and
  `Share::chooseFiles()` extend the public plugins. Screenshots can observe
  recording changes on supported hosts. Review each package README for
  platform support, required permissions and cancellation behavior.
- Native request handling now releases more resources on shutdown, rejects
  malformed results and handles late provider callbacks. The PHP bridge
  registers its functions before optimization. Local updates verify the
  replacement directory and preserve the previous SDK for rollback.

## Other changes in 1.0.0

- A slow preview reload can now recover pending startup calls such as
  `Platform.info` after the poll times out. Update the preview server and
  rebuild Surface Go or your Dev Client together. [Protocol 1](compatibility.md#version-boundaries)
  still supports pairing with older clients.
- macOS exports sign native plugin libraries in `Contents/Frameworks/plugins`
  and seal plugin settings in `Contents/Resources/plugins`. Rebuild apps that
  use Force Update or other desktop settings with the updated SDK.
- Native desktop exports supply the app ID, display name, version, build
  number and development flag to `AppInfo::current()`. Older exports and
  source previews may return `null`.
- The offline kit includes the plugin and Apple integration guides, plus
  a runnable `examples/nsh-shortcut` project.

## Changes for RC.6

Android and iOS native PHP builds add ZIP, zlib and OpenSSL. Archive and
WebSocket can now be selected together for a mobile build. Rebuild both
apps and custom clients; the catalog keeps all 84 RC.5 plugin versions.
See [mobile PHP and TLS trust](plugin-platforms.md#mobile-php-in-rc6).

## Changes for RC.5

The offline catalog has 84 public plugins plus Dev Client. The
[31 new PHP packages](../packages/README.md#new-in-rc5) cover form validation,
search, localization, monetary amounts, undo history, event processing,
scheduling, document exchange and media formats. Each has a runnable example
and an API test. Stock Go keeps 33 packages. Existing selections stay intact
on update; [add packages explicitly](migration-1.0.md).

## Changes for RC.4

- The offline catalog combines 53 public plugins and the separate Dev Client.
  [The 19 additions](../packages/README.md) include data and document tools,
  mobile recording, motion sensors, geocoding, image cropping, printing and reviews.
- Desktop kits include a Battery companion. Unavailable hardware is reported
  explicitly. Recording, printing and reviews depend on OS permissions or services.
- Android preserves application metadata during Gradle staging. The iOS
  geocoder and battery bridge preserve JSON booleans.
- Stock Go keeps its 33 packages. Use a custom client for new native modules.
  RC.4 native mobile PHP lacks ZIP and OpenSSL; the CLI reports incompatible production
  dependencies before staging. See [migration steps](migration-1.0.md).

## Changes for RC.3

Run `surface build hello` with the SDK on the build host. Give each
build a fresh destination. These are application packages; `surface
update` continues to update the SDK.

| Target | Build host | `--format` |
| --- | --- | --- |
| `windows` | Windows x64 | `bundle` (default), `exe`, `msi`, `msix` |
| `macos` | macOS | `app` (default), `dmg`, `pkg` |
| `linux` | Linux | `bundle` (default), `appimage`, `flatpak`, `pacman`, `deb`, `rpm` |
| `android` | Linux + Android SDK | `apk`, `aab` (requires `--release`) |
| `ios` | macOS + Xcode | `app` for development, `ipa` with `--release` |

```text
surface build hello Hello-Setup.exe --platform windows --format exe
surface build hello Hello.msi --platform windows --format msi
surface build hello Hello.msix --platform windows --format msix
surface build hello Hello.dmg --platform macos --format dmg
surface build hello Hello.pkg --platform macos --format pkg
surface build hello hello.deb --platform linux --format deb
surface build hello hello.apk --platform android --format apk
surface build hello --platform ios --format ipa --release
```

Studio's **New build → This computer → Package format** keeps ZIP as
the default. Choose a format available on your machine. Production
packages use `--release`; supply the signing configuration before
starting Studio. For signed Linux packages, use **Download** and
**Download signature** in the completed job. Keep the `.sig` next to
the package and verify it with `gpg --verify build-7.deb.sig build-7.deb`
(substitute your filenames and check the signing key fingerprint).
Remote builds still use their existing workflow formats.

## Changes for RC.2

- NSH 0.11.1 adds `ShortcutInput`, system media controls, unified file
  dialogs and new table and editor methods compared with 0.10.1. Desktop
  navigation now changes pages immediately unless `animation` is set to
  `slide`. Run `surface run examples/nsh-shortcut` from the extracted
  kit with the new SDK. See [Native API](wiki/Native-API.md#moving-from-nsh-0101-to-0111).
- Use `surface plugin update --dry-run` in a managed project to check the
  new catalog and review the exact versions. Back up the project before
  `surface plugin update`. Unchanged packages keep their previous pins.
- Go and the two Dev Clients reject ambiguous pairing links. Returning
  Home discards late plugin replies. Concurrent completions preserve each
  response's UI commands.
- On Linux the development server can watch source edits with inotify.
  Set `SURFACE_WATCH_POLL=1` to force periodic scans. Native applications
  can suspend the PHP timer while idle. Local software X11 displays can
  use GTK's Cairo renderer automatically.
- Pure Web exports can omit the embedded PHP library when both executables
  work independently and no native plugin is installed. Hybrid and Native
  applications retain the library.

## Verification and limitations

Linux desktop acceptance covers the Studio workflow, Native UI, Web,
Hybrid, local assets, Laravel and Symfony. Android testing uses an API 35
x86_64 emulator and test signing. Some providers are simulated or exercised
only through offline error paths. The standalone demo requires no development
server. A preview client requires a trusted worker.

The Windows SDK and companion DLLs are built with MSVC on Windows.
The Windows checks cover PowerShell installation and DPAPI across
process restarts. Wine checks cover compatibility only. The separate
Apple Silicon kit contains the macOS SDK. Tests on the iOS Simulator
cover selected plugins and preview flows. Physical devices, provider
accounts, store delivery, production signing and notarization remain
separate acceptance steps.

Read [migration](migration-1.0.md) and [compatibility](compatibility.md)
before upgrading existing applications.
