# Windows Native SDK (x64)

Run from a Windows x64 machine with Visual Studio 2022 C++ build tools,
Windows SDK and Rust's `x86_64-pc-windows-msvc` target installed. The
Microsoft Visual C++ 2015–2022 x64 Redistributable is needed on machines
running the SDK.

From the repository in PowerShell:

```powershell
rustup target add x86_64-pc-windows-msvc
.\platform\windows\build-runtime.ps1
.\platform\windows\build-sdk.ps1
$sdk = "$PWD\dist\surface-sdk-windows-x64-release"
& "$sdk\surface.cmd" check "$PWD\tests\runtime"
& "$sdk\surface.cmd" new "$env:TEMP\surface-windows-demo"
& "$sdk\surface.cmd" check "$env:TEMP\surface-windows-demo"
& "$sdk\surface.cmd" run "$env:TEMP\surface-windows-demo"
& "$sdk\surface.cmd" build "$env:TEMP\surface-windows-demo"
& "$env:TEMP\surface-windows-demo.surface\run.cmd"
```

`build --installer` (also `--format exe`) creates a single setup program.
`--format msi` uses WiX 3.14 and `--format msix` uses the Windows SDK.
Set `SURFACE_APP_ID`, `SURFACE_APP_LABEL`, `SURFACE_APP_VERSION` and a
positive `SURFACE_APP_BUILD` before building. Leave `app-id`, `app-name`
and `app-info.json` beside `app.exe` when moving a portable application.
See
[Getting started](../../docs/wiki/Getting-Started.md#build-a-windows-installer).
Its source is in `installer/`, a separate crate because it must run without PHP
or the Visual C++ runtime. Test it, then the SDK command that uses it:

```powershell
cd platform\windows\installer; cargo test; cd ..\..\..
.\tests\windows-installer.ps1 $sdk
```

The runtime test checks the embedded extension set and in-memory SQLite;
the demo's `check` prints its count before and after two button events.
The `run` command opens the NSH UI; click Increment to verify interaction.
The SDK directory can be copied as a unit to another Windows machine.
`surface.cmd` supports `new`, `check`, `run`, and `build` for Native
projects. `build` creates a portable application folder with `run.cmd`,
the required runtime libraries and the project source and dependencies.
The bundled PHP CLI stages Composer plugins from the `windows/x64` DLL cache.
For an offline kit, keep the extracted kit in place and use `install.ps1 -From`
so the CLI can find the catalog and native downloads after moving the SDK.
Run `surface.cmd plugin list` to check the catalog.
NSH renders from embedded resources. The target machine does not need Rust or
the original Cargo registry.

## Unicode paths

The Windows launchers set the PHP configuration and extension paths for the
bundled CLI, Studio and Composer. PHP reads these paths before processing UTF-8
arguments. On volumes without usable short names, `windows-php.ps1` creates a
temporary directory junction to the PHP runtime and removes it when PHP exits.
If the temporary directory also has no ASCII alias, set `TEMP` for this shell
to a private local directory with an ASCII path. The project can keep its
Unicode name. The portable app uses the Windows UTF-8 process manifest
(Windows 10 version 1903 or later) and launches directly with `app.exe`.

## PHP evidence

The two exact official PHP 8.5.12 non-thread-safe VS17 x64 archives are
downloaded from the [official Windows release archive](https://windows.php.net/downloads/releases/archives/)
and their SHA-256 digests checked before extraction. `php8.dll` is the
core PHP library; it does not export `php_embed_init`,
`php_embed_shutdown`, or `php_embed_module`. The official runtime ZIP
additionally contains `php8embed.lib`, a static Embed SAPI archive
containing the PHP DLL imports and the actual Embed implementation.

Inspected on Linux using:

```text
$ llvm-readobj --coff-exports php8.dll | grep -E 'Name: (php_embed|php_module_startup|php_request_startup|sapi_startup)'
  Name: php_module_startup
  Name: php_request_startup
  Name: sapi_startup
$ llvm-nm php8embed.lib | grep ' [TD] php_embed_'
00000000 T php_embed_init
00000000 D php_embed_module
00000160 T php_embed_shutdown
```

The development ZIP contains the corresponding `sapi/embed/php_embed.h`
and `php8.lib`; the build links `php8embed.lib` from the runtime ZIP.
NSH `nsh-platform-windows` provides the Win32 / Direct3D backend. The SDK builds only
the Native runtime; the Web backend requires a separate WebView2
implementation.

## Build verification

The NSH runtime passed a cross-compilation check on Linux using `cargo-xwin`,
matching official PHP 8.5.12 archives and a case-corrected Windows SDK header
include path:

```text
$ cargo xwin check --locked --target x86_64-pc-windows-msvc --bin surface --bin surface-app
    Finished `dev` profile [unoptimized + debuginfo]
```

For a local release directory, run the following in a disposable Windows
profile. The first test verifies both launchers, extension loading, child
processes and the archive cache before compilation. The second installs a
local release, builds and relocates standalone applications, and checks DPAPI
storage across restarts and application IDs.

```powershell
.\tests\windows-runtime-cache.ps1 -Archives .surface\windows\php-8.5.12
.\tests\windows-kit.ps1 -Release $kit -Work "$env:TEMP\surface-$([guid]::NewGuid())" -Runtime
```
