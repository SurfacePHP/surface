# Migrating to SurfacePHP 1.0.0

Use a copy of your app and a new SDK directory first. The stable catalog
pins each plugin to 1.0.0. Keep the old SDK, its release folder and
the previous app build until you have verified your data and rollback.

For managed projects, preview changes with `surface plugin update --dry-run`
before running `surface plugin update`. Keep a backup of the project and
its lock file. `surface upgrade --rollback` restores the previous SDK
and Studio; it does not revert project dependencies or user data.

## Rebuilding native desktop exports

Keep the application ID stable across updates. Set `SURFACE_APP_LABEL`,
`SURFACE_APP_VERSION` and `SURFACE_APP_BUILD` before building. Use a positive
integer for the build number (default `1`). The macOS label and ID overrides
are listed below. `AppInfo::current()` reads the exported values; use a
fallback for `null` in source previews and earlier builds.

On macOS, rebuild the entire application to update public settings. The
launcher points `SURFACE_PLUGIN_DIR` at `Contents/Resources/plugins` so
existing settings readers continue to work. Adding JSON next to a signed
library or editing an installed resource can invalidate the app signature.

## Moving an offline project to RC.6

Back up the project and keep the previous SDK, catalog and companion files
together. Point `SURFACE_LOCAL_RELEASE` at the new release directory. Remove
the experimental 19-package catalog from the environment if used: those names
now ship in the public catalog. Any other supplemental catalog must match the
new SDK version and contain no duplicate package names.

Run `surface plugin list`, `surface plugin update --dry-run`, then review
the plan before `surface plugin update`. New packages require explicit
selection, e.g. `surface plugin add money localization form-validator`.
The 53 plugins from RC.4 retain their versions. Remove the 31 new packages
before switching back to an RC.4 catalog or restore the backed-up project and
matching SDK together. Rebuild custom clients after
changing native dependencies. Stock Go remains at 23 native and 10 NSH
packages. All 84 RC.5 plugin versions are unchanged. Use `surface check .
--platform android` or `surface check . --platform ios` and rebuild using
the matching RC.6 runtime. Replace old PHP prefixes and Android templates.
Older native builds lack ZIP and OpenSSL. Remove Archive and WebSocket
before reverting a mobile app to RC.5 or earlier. See [mobile PHP](plugin-platforms.md#mobile-php-in-rc6).

To revert, restore the earlier SDK, release directory and project backup
together. An SDK rollback alone leaves the project's Composer pins in place.

## Packaging an existing project with RC.3

- Keep writable files outside the installation directory. Save an app
  data backup before the first upgrade. Use a stable reverse-DNS ID,
  increment the version, and keep using the same package type and signer.
  Switching between EXE, MSI and MSIX can produce separate installations.
- Windows: set `SURFACE_APP_ID`, `SURFACE_APP_LABEL`, `SURFACE_APP_VERSION`
  (`X.Y.Z`), `SURFACE_APP_PUBLISHER` and optionally `SURFACE_WINDOWS_ICON`
  (ICO for Setup shortcuts and MSIX tiles). `--installer` means `--format exe`.
  Close the running app before updating. If Setup detects a conflicting
  user file or an ambiguous `.surface-old` directory, back up both versions
  and move the conflict aside before retrying. Uninstall through Settings.
  MSI needs WiX 3.14 (`WIX`); MSIX needs the Windows SDK and a publisher
  matching the signing certificate subject (`SURFACE_MSIX_PUBLISHER`).
  `--release` uses `SURFACE_WINDOWS_CERT_THUMBPRINT`. Unsigned MSIX files
  are for inspection. End users need a trusted signature and the x64 VC++
  runtime. MSIX application data can be removed during uninstall.
- macOS: set `SURFACE_MACOS_APP_ID`, `SURFACE_MACOS_LABEL`,
  `SURFACE_APP_VERSION`, `SURFACE_APP_BUILD` and optionally `SURFACE_MACOS_ICON`
  (ICNS). Drag the signed app from the DMG to Applications or use Installer
  for the PKG. Keep the app name and bundle ID stable on updates. Remove
  the app from Applications to uninstall. Release builds need
  `SURFACE_MACOS_SIGN_IDENTITY` (Developer ID Application); PKG also needs
  `SURFACE_MACOS_INSTALLER_IDENTITY` (Developer ID Installer). Notarization
  and stapling remain separate steps before public distribution.
- Linux packages keep their existing dependencies and GPG signing flow.
  For Android retain the upload key and increase the version code. For iOS,
  keep your provisioning profile outside the project; `--format ipa` uses
  the existing device signing flow and writes `SurfacePHP.ipa` under the
  device build directory. No store submission is performed.

## Try the new SDK alongside 0.6.1

On Windows and macOS, follow `START-HERE.md` in the matching kit for
installation. The shell examples below use the Linux x64 kit. Start in
the folder containing its `START-HERE.md`.
Choose a permanent location for this folder. Verify `SHA256SUMS` against
the digest supplied with the kit before trusting the files.

```sh
kit="$PWD"
sha256sum --quiet -c SHA256SUMS
export SURFACE_V1_HOME="$(mktemp -d)"
sh "$kit/start-studio.sh" --install-only
sdk="$SURFACE_V1_HOME/sdk/surface"
"$sdk" --version
"$sdk" plugin list
```

Keep `SURFACE_V1_HOME` set for the rest of this session. Launch Studio
with `sh "$kit/start-studio.sh"`. It uses the SDK under that prefix. Stop
Studio and all running apps before updating the SDK.

1. Back up `app.php`, project sources and assets, `composer.json`,
   `composer.lock`, local package sources, `vendor/` and `.surface/`.
   Back up persistent application data separately. Test with synthetic data.
2. Use a different app ID for a test build. Signing identity and app ID
   affect keychain, storage and provider access. A different ID should see
   an empty store. Keep the production ID and keys out of this trial.
3. Run `"$sdk" check /path/to/project-copy`. For a project using native
   dependencies, prepare them as described below first.
4. Run `"$sdk" run /path/to/project-copy`. Check real input, save and reload
   a PHP edit, then stop the process. Export to a new directory with
   `"$sdk" build /path/to/project-copy /path/to/new-export`. Run
   `/path/to/new-export/surface` with the server stopped.

## Native apps moving from NSH 0.11.1

The integration runtime uses NSH 0.12.0. Rebuild Go, Dev Clients and
standalone apps with the same SDK. Keep the previous kit for rollback.
Follow the [0.12 migration notes](wiki/Native-API.md#moving-from-nsh-0111-to-0120)
and check layouts that use percentages, scroll borders or custom title bars.
Test controlled input, editor documents and interrupted animations.
`WebView` rejects `javascript:` sources; use `Element.injectJavaScript`
for trusted scripts. On Android, set `audioSession` to `playback` on videos
that should continue in the background. Recheck HTTPS and WSS with the
app's network security configuration.

## Native apps moving from NSH 0.10.1

RC.2 uses NSH 0.11.1. Rebuild Android apps and Dev Clients from the matching
Java and native sources. Mixing an old runtime archive with new Java classes
can break JNI calls. Inspect the rebuilt desktop SDK with `"$sdk" --nsh-api`.

- Check desktop navigation: use `animation: "slide"` on `NavPage` to keep
  sliding transitions. The new default on desktop is immediate.
- Check saved `DataTable` column order, including hidden columns.
- `Picker.pickFolder` used to return documents. `FileDialog.openFolder` returns
  a path or `null`. The SurfacePHP services `FileDialog.open` and
  `FileDialog.save` keep their previous return types.

See the [native API changes](wiki/Native-API.md#moving-from-nsh-0101-to-0111)
for the new component, methods and module calls.

## Choose the project's dependency workflow

**New native app using the local kit.** Run `"$sdk" new "$SURFACE_V1_HOME/App"`
and change to that directory. Add the packages your app uses in one command,
for example `"$sdk" plugin add device clipboard`. Copy your source files
and assets into this new project. Keep both `require getenv('SURFACE_AUTOLOAD');`
and `require __DIR__ . '/vendor/autoload.php';` in the entry point.
Review the diff before moving more files.

**Project already managed by `surface plugin`.** Keep the matching kit.
In a fresh copy containing just the app sources, assets, `composer.json`
and `composer.lock`, run `"$sdk" plugin sync`. It verifies the selected
versions and recreates `vendor/` and `.surface/local/` from the catalogs.
To adopt a newer local kit, work on a complete copy with its managed
`.surface/local` state. Point the new SDK at the matching catalogs and run
`"$sdk" plugin update --dry-run` to review changes and verify the archives.
Then use `"$sdk" plugin update` for the offline Composer install. Review
`composer.lock` and the installed package versions. Keep the original app
copy when rolling the SDK back. The new CLI rejects implicit downgrades
on `plugin add`, `remove`, `sync` and `update`. Use the matching project
copy with each SDK, especially when returning to an older CLI.
If a file changed under `vendor/` or `.surface/local/`, or the lock file
changed locally, back up and compare those files first. Keep independent
source edits in your own package. A failed install leaves the previous
managed files in place. Do not discard a recovery backup under `.surface/`.

**Existing Composer app, framework or custom repositories.** Keep using
Composer. In a copy, add a `type: artifact` repository pointing at the
trusted kit's `catalog/packages` directory. Composer needs `ext-zip`.
For a native app using the embedded runtime, declare the matching SDK in
`provide.surfacephp/surface`. Require the exact versions from the kit's
`versions.json`. Retain your existing autoload, scripts, dependencies and
platform settings. Check the proposed lock diff with a targeted
`composer update --dry-run --no-plugins --no-scripts`. Offline installs need
local copies of every dependency. Do not mix a custom vendor tree with the
managed installer. Remove obsolete path repositories only after validating
their replacement and saving local changes.

Rebuild native apps and Dev Clients after changing native packages,
permissions or app IDs. A PHP reload cannot change an installed binary.
Check the package README for platform-specific deadlines and cancellation
values. Catch argument errors before dispatch and handle rejected requests
in the error callback. After a timeout in an editor, check whether a change
was saved before repeating it.

For preview, update the server and rebuild Surface Go or the Dev Client
from the same source. Pair again and edit a label while the app is open.
Check that the new label appears and that app state survives the edit.
Older protocol 1 clients still pair. If a reload takes longer than the
six-second poll timeout and the app stops updating, save a fresh edit to
restart the worker. Check the result before repeating any user action.

On macOS, `Network::status()` now uses the same path snapshot as iOS.
Check `connected` for a route. `internet`, `validated` and `metered` are
`null` when the system cannot report those capabilities. A captive portal
may provide a route without access to your server. Check the actual request
and use strict comparisons if your UI distinguishes unknown from `false`.

## Exercise update and rollback on a disposable SDK

The following Linux example uses the new installer with a **separate**
0.6.1 release directory. Set `previous` to the absolute path of that old
release, including its ZIP and metadata. Use a simple absolute path to the
new kit for this exercise with the old updater. Start a fresh shell in the
new kit directory.

```sh
kit="$PWD"
previous=/path/to/old-release
trial="$(mktemp -d)"
export HOME="$trial" SURFACE_INSTALL_DIR="$trial/sdk"
export SURFACE_STUDIO_DATA="$trial/studio"
sh "$kit/install.sh" --from "$previous"
cli="$trial/sdk/surface"
"$cli" new "$trial/App"
"$cli" check "$trial/App"
read -r candidate checksum < "$kit/install-linux-x64.txt"
export SURFACE_RELEASE_INDEX="$kit/release-index.json"
"$cli" update --check "$candidate"
"$cli" upgrade "$candidate"
unset SURFACE_RELEASE_INDEX
"$cli" --version
"$cli" check "$trial/App"
"$cli" update --rollback
"$cli" --version
"$cli" check "$trial/App"
```

Expect 0.6.1 → the requested candidate → 0.6.1. Rollback swaps the SDK
with the single saved predecessor. Calling it again restores the candidate.
SDK rollback leaves project files, lock files, app data and Studio data
alone. Restore your own data backup separately if your app changed its
schema. Keep the launcher-managed SDK in its original prefix; the launcher
checks the release path and checksum and refuses a different installation.

From a source tree, `php tests/local-release.php "$kit" --previous "$previous"`
also tests corrupt archives, intact project files and a relocated standalone
build. It uses temporary copies of both SDKs. See [compatibility](compatibility.md)
for the platform and protocol boundaries.
