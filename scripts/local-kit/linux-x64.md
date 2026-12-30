# SurfacePHP for Linux x64 · release candidate

Extract the entire kit into a permanent directory. The installed SDK uses
the files here for offline packages, native libraries and local updates.
`versions.json` lists the exact SDK, Studio, plugin and source revisions.
This is a development build. Use a separate workspace from a stable SDK.

[Release notes](docs/release-1.0.0.md) · [Migration](docs/migration-1.0.md) · [Compatibility](docs/compatibility.md)

## Start Studio

From this directory, on Linux x64 with a graphical session, GTK 4 and `unzip`:

```sh
sha256sum --quiet -c SHA256SUMS
sh start-studio.sh
```

Open <http://127.0.0.1:8731/>. The launcher installs the SDK once under
`$HOME/SurfacePHP-<version>/sdk` and keeps its own Composer and Studio data.
If the location is occupied, set `SURFACE_V1_HOME` to a fresh absolute path.
Stop the server with Ctrl+C before switching kits.

To try the NSH 0.11.1 shortcut recorder after installing the SDK, run
these commands from the extracted kit. Focus the input, press Ctrl+K,
then press Backspace to clear it.

```sh
read -r version digest < install-linux-x64.txt
cli="${SURFACE_V1_HOME:-$HOME/SurfacePHP-$version}/sdk/surface"
"$cli" run examples/nsh-shortcut
```

## Create and export an app in Studio

Start Studio again with `sh start-studio.sh` if you stopped it.

1. Select **New project**, enter a new absolute path and click **Create project**.
2. Under **Plugins**, install `surfacephp/device`.
3. Replace `app.php` with `examples/device/app.php`. Click **Check project**,
   then **Run locally**. Expect `Updated linux`. Click **Increment** once.
4. Change `Updated` to `Detected`, save and check that the text changes
   while the counter stays at `Count: 1`.
5. Click **Stop task**, **Desktop build**, then **Download**. Stop Studio,
   extract the downloaded ZIP and run `./Application/surface`. The exported
   app has its own runtime and starts at `Count: 0`.

## Verify from a clean directory

With PHP 8.4+ with ext-zip and `unzip`, the following commands run the included
Studio export and exercise installation, native loading and package removal
in disposable workspaces. They use the offline catalog.

```sh
sh verify.sh
sh verify.sh --package files --package clipboard
sh verify.sh --combined-only
```

To keep `results.json` and command logs from any `verify.sh` run, set
`SURFACE_VERIFY_REPORT` to a new absolute directory outside the kit.
Use the full path without symbolic links, `..` or a trailing slash. For
example, `SURFACE_VERIFY_REPORT="$HOME/Device check" sh verify.sh` checks
the Device example. With no output directory the script removes its
temporary files on exit. To run the check directly and keep a report:

```sh
php checks/acceptance.php . --platform linux --package device --report "$(mktemp -d)/results"
```

## Android

The Linux kit includes native and Web templates for ARM64 and x86_64.
Install Android SDK platform 36, build tools 36.0.0 and a JDK, and set
`ANDROID_HOME`. For a local debug APK:

```sh
kit="$PWD"
sh start-studio.sh --install-only
read -r version digest < install-linux-x64.txt
cli="${SURFACE_V1_HOME:-$HOME/SurfacePHP-$version}/sdk/surface"
work="$(mktemp -d)"
"$cli" new "$work/App"
cd "$work/App"
"$cli" plugin add device
cp "$kit/examples/device/app.php" app.php
"$cli" check
SURFACE_ANDROID_APP_ID=dev.example.device SURFACE_ANDROID_LABEL=Device \
  "$cli" build . "$work/device.apk" --platform android
```

The local catalog contains 84 plugins plus the separate Dev Client.
Android packages with external SDKs may also require a populated Gradle
cache. The kit supplies no production signing credentials. Use local builds;
Studio's remote build template requires a separately signed release channel.
