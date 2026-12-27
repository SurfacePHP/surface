# SurfacePHP 1.0.0 release candidate

This local release is for evaluation. Start with `START-HERE.md` in the
kit. Use a new SDK prefix and keep the kit at its original path.

## Changes since 0.6.1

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

## Changes for RC.2

- NSH 0.11.1 adds `ShortcutInput`, system media controls, unified file
  dialogs and new table and editor methods compared with 0.10.1. Desktop
  navigation now changes pages immediately unless `animation` is set to
  `slide`. Run `surface run examples/nsh-shortcut.php` from the extracted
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
