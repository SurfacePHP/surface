# SurfacePHP 1.0 · local kit

Keep this directory together. The installer records its absolute path for
the package catalog, native libraries and local updates. Put it in its
permanent location before installation. Only use trusted local files.

[Release notes](docs/release-1.0.0.md) · [Migration from 0.6.1](docs/migration-1.0.md) · [Compatibility](docs/compatibility.md)

## Linux x64

From the directory containing this file, with a graphical session and `unzip`:

```sh
sha256sum -c SHA256SUMS --quiet
sh start-studio.sh
```

The launcher installs into `$HOME/SurfacePHP-<version>/sdk` once. See
`versions.json` for the exact SDK and component versions. The launcher keeps
Studio data in the same workspace, leaves `PATH` alone and refuses to
replace another SDK. Set `SURFACE_V1_HOME` to a new absolute directory to
use a different workspace. Open <http://127.0.0.1:8731/> if the browser
does not open. Use `--no-open` for manual browser launch.

1. Click **New project**, enter the full path of a new directory and click
   **Create project**. Use **Import** to open an existing project.
2. Under **Plugins**, enter `surfacephp/device` and click **Install plugin**.
   Studio takes full Composer names. The CLI also accepts `device`.
3. Edit the project's `app.php`. Replace `'Hello, SurfacePHP!'` with
   `'Detected '.strtolower(\Surface\Device\Device::info()['platform'])`.
   The complete example is `examples/device/app.php`.
4. Run **Check project**, then **Run locally**. Expect `Detected linux`.
   Press **Increment** once. Change `Detected` to `Updated` and save.
   Expect `Updated linux` and `Count: 1` in the same window.
5. Click **Stop task**, then **Desktop build** and **Download**. Stop Studio
   with Ctrl+C. Extract the downloaded ZIP into an empty directory, then run
   `./Application/surface` from there. The exported app starts at `Count: 0`.

To run the included Studio export directly, without an installation:

```sh
demo="$(mktemp -d)"
unzip -q examples/device-linux-x64.zip -d "$demo"
"$demo/Application/surface"
```

### Automated checks

On Linux x64 with PHP 8.4+ with ext-zip and `unzip`, use an empty, disposable HOME
to check the included standalone example and a clean installation. No
checkout or account is required. Pick a package by its Composer name or
short name. Run from the kit directory:

```sh
sh verify.sh
sh verify.sh --package files --package surfacephp/clipboard
sh verify.sh --combined-only
php checks/acceptance.php . --platform linux --report "$(mktemp -d)/results"
```

The first command exercises Device. The second checks two isolated projects
and their combination. The third checks all packages together. The last
command checks each package and the combination, retaining `results.json`
in the named directory. These checks verify package files, discovery, ABI,
standalone startup and removal. They never contact live service providers.
For desktop or emulator checks, follow [Local acceptance](docs/local-acceptance.md)
with the matching source kit.

### Command line

```sh
kit="$PWD"
sh start-studio.sh --install-only
read -r version digest < install-linux-x64.txt
sdk="${SURFACE_V1_HOME:-$HOME/SurfacePHP-$version}/sdk/surface"
work="$(mktemp -d)"
"$sdk" new "$work/My App"
cd "$work/My App"
"$sdk" plugin list
"$sdk" plugin add device
cp "$kit/examples/device/app.php" app.php
"$sdk" check
"$sdk" build . "$work/Export"
"$work/Export/surface" --check
```

Expect `Updated linux` in both checks. To develop interactively, run
`"$sdk" run .`. To test another package, use `"$sdk" plugin add NAME` in
a fresh project and follow `vendor/surfacephp/NAME/README.md`. Rebuild
after changing native dependencies. Use `plugin remove NAME` to uninstall
or `plugin sync` to restore a managed project. After an SDK upgrade, preview
new pins with `plugin update --dry-run`, then apply them with `plugin update`.
For Android packages with
external SDK dependencies, first provision the required Gradle cache.

## Android

`android/` contains ARM64 + x86_64 APKs signed with local test keys.
`device.apk` runs on its own. `go.apk` has 23 native plugins and 10 NSH
packages. AdMob requires a separate configured build. `dev.apk` and
`custom.apk` exercise the built-in and separate Dev Client launchers.
Use a disposable emulator with API 33 or newer. For a running emulator,
use its exact serial (example: `emulator-5554`).

```sh
adb -s emulator-5554 install --no-incremental --no-streaming "$kit/android/go.apk"
adb -s emulator-5554 reverse tcp:8765 tcp:8765
"$sdk" dev . --port 8765
```

Open Surface Go. Enter the displayed loopback address and temporary token,
or scan the terminal QR with a supported camera. Keep pairing codes private.
Stop the worker with Ctrl+C. The standalone APK does not require pairing.
For a new standalone build install Android SDK platform 36, build tools
36.0.0 and a JDK, set `ANDROID_HOME`, then run:

```sh
SURFACE_ANDROID_APP_ID=dev.example.device SURFACE_ANDROID_LABEL=Device \
  "$sdk" build . "$work/device.apk" --platform android
```

## Windows x64

Use a new destination, PowerShell and the Microsoft Visual C++ x64 runtime.
From the release folder:

```powershell
$version = (Get-Content -Raw .\versions.json | ConvertFrom-Json).sdk
$sdk = Join-Path $HOME "SurfacePHP-$version"
.\install.ps1 -From $PWD.Path -Destination $sdk
& "$sdk\surface.cmd" --version
& "$sdk\surface.cmd" studio
```

To check the installer and run seven portable launches (including SQLite
and DPAPI across process restarts) in a new test directory using PowerShell 7:

```powershell
.\checks\windows-kit.ps1 -Release $PWD.Path -Work (Join-Path $env:TEMP ("Surface-" + [guid]::NewGuid())) -Runtime
```

## Apple probes

From this directory on a Mac with PHP 8.4+ with ext-zip and Xcode:

```sh
reports="$(mktemp -d)"
php checks/macos-probes.php --report "$reports/macos.json"
bash checks/ios-probes.sh --report "$reports/ios.json"
```

Both commands use the bundled catalog and verify the package hashes before
compiling local sources. Expect 11 macOS plugin results and three stages
on a new disposable iOS 17+ iPhone Simulator. Use `--check-sources` to
verify input files on another host. This skips compilation and execution.

This local release candidate contains Linux and Windows SDKs, plus local
Android test builds. The Apple probes require a Mac; install the separate
Apple Silicon kit for the macOS SDK. See the acceptance report for native
Windows and Apple results. Wine tests cover compatibility only. Physical
hardware, live providers and production signing need separate verification.
Use local builds. Studio's remote build template requires the signed release
channel.
