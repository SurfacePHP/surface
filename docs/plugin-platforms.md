# Platform plugins

## Mobile PHP in RC.6

The native Android and iOS builds include ZIP, zlib, Filter and OpenSSL.
Use `surface plugin add archive websocket` and rebuild the application or
custom Dev Client. Composer installation alone cannot upgrade embedded PHP.
Keep ZIP input and output under the canonical path of a writable directory
(for example `realpath(getenv('SURFACE_DATA_DIR'))`). Archive refuses symlinks.

For `wss://`, the app bundles the [Mozilla roots distributed by curl](https://curl.se/docs/caextract.html)
dated 2026-12-03, with the MPL 2.0 license. PHP uses `SSL_CERT_FILE` for
this snapshot. Android embedded PHP explicitly loads the absolute path
when neither a stream nor PHP configuration specifies a CA file or directory.
Its trust decisions can differ from the device keychain;
updating the roots requires a rebuilt app. Peer and host verification stay
enabled. Update the digest, root count, launchers and probes together when
refreshing the snapshot. The build checks SHA-256 even for offline inputs
`SURFACE_MOBILE_CA_FILE` and `SURFACE_MOBILE_MPL_FILE`.

The two-launch tests create, inspect and extract a compressed ZIP, reject
an untrusted loopback server, then trust a temporary test root for one WSS
connection, exchange text and close the connection. The private keys stay
on the runner. These tests cover a local TLS peer; they do not exercise
public networks, proxies or device-specific trust policies.

## RC.5 additions

The [31 portable PHP packages](../packages/README.md#new-in-rc5) target Linux,
Windows, macOS, Android and iOS with the same API. They require no new native
modules or device permissions. UI models need application code for rendering
and input. Background scheduling and network transport remain with the app.

## RC.4 additions

See the [package index](../packages/README.md) for the 19 additions. Audio
Recorder, Geocoding, Image Cropper, In-App Review, Printing and Sensors target
Android and iOS only. Battery needs a native backend and a power source that
reports a charge level. Archive requires ZIP; WebSocket requires OpenSSL and
Filter. The stock mobile PHP builds through RC.5 lack ZIP and OpenSSL.

## Android hardware probe

For the 13-plugin Android hardware probe, run `composer install` in
`tests/runtime/android-checks` and build the dual-ABI APK with
`SURFACE_ANDROID_PROJECT=$PWD/tests/runtime/android-checks`,
`SURFACE_ANDROID_APP_ID=dev.surfacephp.checks`, `SURFACE_ANDROID_LABEL='Surface Checks'`
and `SURFACE_ANDROID_OUTPUT=$PWD/dist/surface-checks.apk`.
Run `bash tests/run-android-emulator.sh checks dist/surface-checks.apk` with
English and Russian Tesseract data. The disposable emulator checks camera
permission denial and retry, pulse dispatch, shortcut creation, background
completion, version comparison and two system camera captures decoded by a
separate share recipient. Physical vibration and launcher behavior need a device.
The fixture also runs the NFC plugin's NDEF encoder and decoder against Android
framework records (UTF-8, UTF-16, empty, read-only and capacity limits) and
captures Native Maps intents for display, search and directions. These checks
do not exercise NFC radio I/O. The separate in-app map test opens the native
dialog, drags, zooms, recenters and closes it. Set `SURFACE_TEST_LIVE_MAP=1`
to require completed OpenStreetMap tile loads at both zoom levels.

Optional Composer packages share the PHP request API. Implementation
availability differs by OS; an unavailable capability fails explicitly
and never simulates success.

### Desktop support in source builds

The following overrides the release table below when building from `main`
with the plugin revisions pinned by the SDK submodules. Build the
plugin for the target architecture and stage it in the application cache.
These are source capabilities; Windows cross-builds and macOS Rust checks
do not verify native UI, permissions or hardware.

| Package | Desktop behavior |
| --- | --- |
| Camera | Linux and Windows: FFmpeg after confirmation. macOS: ImageKit camera sheet, JPEG or cancellation. Set `SURFACE_MACOS_CAMERA_REASON` when packaging. |
| Location | Linux: XDG portal. macOS: one Core Location fix with authorization and timeout. Windows requires location access. |
| Background Tasks | Persistent deadlines. Drain on resume. Notifications are best effort while running; no wakeup of a closed app. |
| Force Update | Compile each release with `SURFACE_APP_BUILD` and `SURFACE_UPDATE_URL`. Opens an HTTPS page. |
| Screenshots | Linux: interactive portal, potentially the entire screen. macOS: window picker. Windows: PrintWindow. No protection against capture. |
| Shortcuts | XDG applications, Windows Start menu or macOS `.command` launchers. Handle launch IDs once; no automatic pinning. |
| Push | Optional HTTPS ntfy subscription while running. Configure `SURFACE_NTFY_SERVER`, `SURFACE_NTFY_TOPIC` and a read-only `SURFACE_NTFY_TOKEN` for a private topic. |
| QR Scanner, Contacts, Calendar, Native Maps, Share | Image files, vCard, iCalendar, external maps and mail handoffs respectively where no native picker is available. |
| Speech | Linux requires FFmpeg and whisper-cli. See the plugin README for model configuration. |

### Release baseline

| Plugin | Android | Linux | Windows | macOS | iOS/iPadOS | tvOS |
| --- | --- | --- | --- | --- | --- | --- |
| [AdMob](https://github.com/SurfacePHP/admob) | Demo ads verified on emulator | Unavailable | Unavailable | Unavailable | Demo ads verified on iOS simulator | Unavailable |
| Device | Verified | Verified | Verified | Source | Source | Source |
| QR Scanner | QR and barcodes (ZXing) | Unavailable | Unavailable | Unavailable | AVFoundation (unverified) | Unavailable |
| Clipboard | Implemented | Wayland/X11 | Read/write verified; RDP clipboard contention observed | NSPasteboard | UIKit | Unavailable |
| Files | Document picker | Zenity/KDialog | Picker opened and cancellation verified | Open panel | Document picker | Unavailable |
| Notifications | Local | Desktop service | Local toast accepted by Windows; desktop identity registered | UserNotifications | Local | Unavailable |
| Network | Implemented | NetworkManager | Verified | SystemConfiguration | Network framework | Network framework |
| Secure Storage | Keystore | Secret Service | DPAPI round-trip verified | Keychain | Keychain | Keychain |
| Camera | System JPEG capture (thumbnail or full resolution) | Unavailable | Availability only | See plugin limitations | System JPEG capture | Unavailable |
| Biometrics | System prompt | Unavailable | Pending | LocalAuthentication | LocalAuthentication | Unavailable |
| Haptics | Implemented | Unavailable | Built; hardware dependent | Hardware dependent | Hardware dependent | Unavailable |
| Location | One-shot | Unavailable | Built; permissions dependent | See plugin limitations | Foreground Core Location | Unavailable |
| Share | Text and private files via chooser | Unavailable | Pending | Native sharing | Share sheet | Unavailable |
| Permissions | Declared permissions | Unavailable | Pending | OS-specific | Camera, microphone, contacts, notifications | Unavailable |

Additional mobile packages (development builds). The table describes Android
API 33+ behavior. See the [iOS backend matrix](../platform/apple/plugins/README.md)
for differences including Bluetooth identifiers, background scheduling,
NFC entitlements, dynamic shortcuts and screenshot protection.

| Package under `surfacephp/` | Android scope |
| --- | --- |
| `text-to-speech` | System voice, locale, speed and stop; requires an installed engine |
| `contacts` | Pick one phone number or open the new contact editor |
| `calendar` | Open event editor or view date; Unix seconds |
| `nfc` | Read or replace text on formatted NDEF tags in the foreground |
| `force-update` | Compare installed versionCode with a supplied minimum; open Play Store |
| `shortcuts` | Dynamic actions and user-pinned icons; consume the ID on launch or resume |
| `screenshots` | Capture the app window to private PNG cache or protect it with FLAG_SECURE |
| `background-tasks` | JobScheduler completion IDs and optional notifications, no background PHP |
| `native-maps` | Native Android map dialog with an OSM marker, pan and zoom; external search and directions |
| `ble` | Nearby device access, scan, one GATT connection, binary reads and acknowledged writes |

In Surface Go, shortcuts, build numbers, jobs and captures belong to the client.
Install the PHP package on the development machine too. A successful handoff
to another app does not confirm that the user saved a record or completed a route.
`Contacts::add()` and `Calendar::add()` accept `waitForResult: true` to return
`saved` on Android `RESULT_OK` or `unconfirmed` when the editor closes without
confirming. Some editors do not distinguish a save from cancellation.

### Package probes

From a recursive checkout with the development SDK, PHP 8.4+, Cargo, Xwayland,
xauth, Tesseract and ImageMagick installed:

```sh
composer install --working-dir=apps/surface-go
SURFACE_PLUGINS_ONLY=1 SURFACE_SDK="$PWD/dist/surface-sdk-dev/surface" \
  php tests/gui.php .surface/plugins-ui
```

The Linux window test reads back editor, rich document and terminal content,
clicks an emoji, and checks chart geometry, TeX and PHP syntax colors in
`plugins.png`. Bar and line helpers now default to `fill-blue-500` and
`stroke-blue-500`. Include a paint class when overriding the classes. The test also
round-trips push thread preferences and checks unavailable-service responses.
Push delivery, speech transcription and photo access need supported providers.
NSH's embedded photo picker requires iOS 17+. Use `Photos::pick()` for the
system image chooser on Android, even when `Photos::access()` is unavailable.
Android push registration needs a provider binding; notification permission
alone cannot provide a device token.

```sh
CARGO_BUILD_JOBS=1 cargo test --locked --manifest-path nsh-backend/Cargo.toml \
  --test push_provider -- --test-threads=1
```

This headless test registers a process-local NSH provider and checks token
delivery, a structured foreground notification, token rotation and a
registration error through the native service dispatcher. It does not use
FCM or APNs.

For Android, build the test application with the selected native features:

```sh
composer install --working-dir=tests/runtime/android-intents
CARGO_BUILD_JOBS=1 SURFACE_ANDROID_PROJECT="$PWD/tests/runtime/android-intents" \
  SURFACE_ANDROID_APP_ID=dev.surfacephp.intents SURFACE_ANDROID_LABEL="Surface Intents" \
  SURFACE_ANDROID_OUTPUT="$PWD/dist/intents-services.apk" bash platform/android/build-apk.sh
SURFACE_ANDROID_EPHEMERAL=1 bash tests/run-android-emulator.sh intents dist/intents-services.apk
bash tests/run-android-emulator.sh providers dist/intents-services.apk
```

This probe targets the English 1080×2400 API 35 emulator with Google Contacts,
Calendar and a speech service. It uses Tesseract and ImageMagick. It creates a
disposable contact and image, checks microphone denial, photo and contact
cancellation, selection, and a jump to June 2030. Without a synchronized
calendar, the event test checks the missing-calendar notice or account setup prompt only.

The separate `providers` run always creates disposable emulator data. It
installs a test APK with an Android RecognitionService returning deterministic
partial and final transcripts, and a small calendar editor for local accounts.
The runner checks the final transcript in PHP, saves the event through the
editor, then queries Android CalendarProvider for its title, start and duration.
This exercises framework callbacks and real calendar storage without a Google
account or microphone input. The test APK is not part of Surface Go or the SDK.

On a Redmi Note 15 Pro 5G running Android 17, Russian speech playback, BLE
discovery and NFC tag inspection (IsoDep/NfcA, no NDEF) were verified.
The Android 35 emulator connected to a virtual peripheral advertising no
name, read its GAP Device Name, wrote and read unsigned bytes and disconnected. Physical GATT connections
and NDEF text transfers still need separate verification.

Windows x64 DLLs and embedded PHP 8.5.12 were tested in a Windows 11 LTSC
VM using WinBoat. The native GUI ran, device/network results and DPAPI
round-trip succeeded, and the document picker cancellation returned
normally. Camera availability reported no camera, haptics reported no
compatible hardware, and location reported unavailable or denied
permission; those results do not verify physical hardware. A slow
initial DLL load was reproduced and native requests now prepare DLLs
off the application thread on Windows. Notification submission returned
success in both the native test and GUI; delivery visibility was not
verified. Apple implementations and build scripts require
Xcode compilation and device tests. Android compilation and the full
showcase APK were verified; Network was exercised on an emulator and
the showcase was installed on a physical ARM64 phone.

Linux Clipboard, Notifications, Network and Secret Service round-trip
were verified. File picker cancellation and file reading were verified
with a controlled picker test. Linux requires the documented desktop
tools/services for its supported operations.

## Build

To run the Android plugin probe, copy `tests/runtime/android-plugins/app.php`
and the installed `apps/surface-go/{composer.json,vendor}` into a temporary
project. Build it with the application ID `dev.surfacephp.pluginsprobe` and
run `bash tests/run-android-emulator.sh device /path/to/probe.apk dev.surfacephp.pluginsprobe`.
The fixture displays the Device result only after checking the version,
hardware availability, shortcut lifecycle, job scheduling and cancellation,
PNG capture and window protection.

The radio fixture includes only BLE, NFC and system speech. Build it using
the Android source toolchain or a current SDK Android template. The BLE test
uses a PHP GATT peripheral with the emulator's virtual Bluetooth controller. It
does not connect to physical devices. Use the APK on a phone for NFC and
speech checks.

```sh
composer install --working-dir=tests/runtime/android-radio
SURFACE_ANDROID_PROJECT="$PWD/tests/runtime/android-radio" \
SURFACE_ANDROID_APP_ID=dev.surfacephp.pluginsprobe \
SURFACE_ANDROID_LABEL="Surface Hardware" \
SURFACE_ANDROID_OUTPUT="$PWD/dist/surface-radio.apk" \
CARGO_BUILD_JOBS=1 bash platform/android/build-apk.sh
SURFACE_ANDROID_EPHEMERAL=1 bash tests/run-android-emulator.sh ble dist/surface-radio.apk
```

```sh
bash scripts/build-plugins.sh linux
```

On macOS:

```sh
bash platform/macos/build-plugins.sh
```

On Windows:

```powershell
.\platform\windows\build-plugins.ps1
```

iOS and tvOS compile selected installed plugins during
`platform/apple/build-app.sh`. The SDK must have all appropriate signing
and platform development dependencies.

Plugin sources live in independent repositories checked out under
`plugins/<name>/`. The development showcase uses local Composer path
repositories; only selected plugin code becomes part of an application.
