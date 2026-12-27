# Local acceptance

Use the kit's `START-HERE.md` for an installed SDK, the standalone demo
and the fast checks. `checks/acceptance.py` in the kit is self-contained.
The functional profiles below need the **matching source distribution**.
Run them on a Linux x64 test host, one command at a time.

## From a clean directory

Use absolute paths and a new output directory for each run. Check the
manifest against the digest supplied with the release before using any
scripts. The SDK install, Composer home, data and test projects are temporary.

```sh
kit=/absolute/path/to/kit
work="$(mktemp -d)"
(cd "$kit" && sha256sum -c SHA256SUMS --quiet)
python3 -B "$kit/checks/acceptance.py" "$kit" --platform linux \
  --package device --package surfacephp/files --report "$work/packages"
(cd "$kit/sources" && sha256sum -c SHA256SUMS --quiet)
python3 "$kit/sources/restore-source.py" "$work/source"
cd "$work/source"
python3 -B tests/acceptance-runner.py
python3 -B tests/acceptance.py "$kit" --platform linux --profiles-only \
  --profile cli --profile pairing --report "$work/cli"
```

Python 3.11+, `unzip`, Bash and the SDK's Linux runtime libraries are
required. For functional profiles enable unprivileged user and network
namespaces and install `unshare`, `setpriv` and `ip`. The runner gives
each functional command its own loopback network. It does not use a
running Studio or a developer's ADB server. Prepare dependencies before
the offline run. Keep any test accounts and production credentials out
of the environment, fixtures and reports.

## Choosing coverage

- Repeat `--platform` to check several targets. Linux is the default.
  Repeat `--package` to select exact slugs or Composer names. An unknown
  package fails the install check. Omitting this option selects the catalog.
- By default, build an empty control project, each selected package in
  isolation and a combined project for a selection of two or more.
  `--combined-only` keeps the control and one combined project. The driver
  checks Composer versions, file contents, discovery and removal. Linux
  checks standalone startup and ABI. Android builds and inspects both ABIs.
  For templates with `runtime.zip`, it compares the four compressed library
  payloads in every signed APK against the installed SDK. The DEX class
  tables must define each selected Java plugin and both host interfaces
  exactly once. A reference alone does not qualify.
  `--check-only` limits Android to configuration. `--keep-apks` saves
  matrix APKs and the Native profile's build outputs. iOS checks source
  selection and link inputs. Windows and macOS check library selection
  with `--assets` pointing at the cross-build output root.
- To split a long run or retry a failed build, use `--group` with `empty`,
  a selected package slug or `combined`. For example, `--group device
  --group files` runs only the two isolated projects. The combined app
  still uses the full `--package` selection (all packages by default).
  Each run performs a new install and records only the requested projects
  under `projects` in its own report. A partial report covers just those
  projects. Use the same kit, fixtures, targets and runner for every part.
  Run functional profiles separately.
- `--previous /path/to/old-kit` adds a disposable upgrade, damaged
  archive, recovery and rollback. Use real releases with different versions.
- Repeat `--profile` to add functional cases, or use `--profiles-only`
  to install the kit and run just those cases. A package filter selects
  matching **groups** of functional cases. A group may exercise several
  packages together. CLI, framework, Studio and launcher tests cover
  their own fixed projects. Profiles require a matching target.

```sh
python3 -B tests/acceptance.py "$kit" --profiles-only --platform linux \
  --profile studio --profile native --profile web --report "$work/desktop"
python3 -B tests/acceptance.py "$kit" --profiles-only --platform android \
  --profile plugins --package qr-scanner --report "$work/scanner"
python3 -B tests/acceptance.py "$kit" --profiles-only --platform android \
  --profile pairing --profile third-party --report "$work/preview"
python3 -B tests/acceptance.py "$kit" --profiles-only --platform android \
  --profile jvm --android-json /path/to/android-json.jar --report "$work/jvm"
```

| Profile | Target and observation |
| --- | --- |
| `cli` | Linux: CLI errors, NSH API, templates, standalone variants, offline package updates, dry runs and installed ELF checks (`readelf`, `ldd`) |
| `studio` | Linux: launcher, fresh SDK, project creation and import, Device, edit and repair, ZIP and input after relocation |
| `native` | Linux / Android: displayed controls, keyboard input, navigation and state |
| `web` | Linux / Android: plain PHP and local JS. Linux also exercises Hybrid, plugin permissions and child shutdown |
| `frameworks` | Linux / Android: Laravel and Symfony, sessions, reactive input, uploads and downloads |
| `plugins` | Linux / Android: standalone plugin operations and unavailable services. The Android suite includes an AdMob test build, virtual QR camera and GATT peripheral |
| `jvm` | Android Java callbacks on a local JVM, installed from the catalog. One group covers 13 plugins with a manual clock. AdMob runs separately with inert providers. No AVD or ad requests. |
| `pairing` | Linux: installed SDK, Go sources with 33 catalog packages, both launchers, synthetic scanner and clipboard, real loopback preview and reload. Android: shipped Go and both Dev Clients, QR, manual entry, reload, reconnect, incompatible protocol |
| `third-party` | Android: skeleton, standalone Echo and preview with a separate client |
| `windows` | Windows target on Linux: PowerShell installation and optional Wine compatibility |
| `apple` | iOS / macOS targets on Linux: privacy declarations and Objective-C callbacks with synthetic providers. iOS also checks the source builder and C ABI |
| `additional` | Explicitly supplied test driver and matching supplemental catalog |

### Test host

- **Desktop:** PHP 8.4.1+ with curl, XML, mbstring and POSIX, Cargo and
  the cached `tests/x11/Cargo.lock` dependencies, X11/XTest libraries,
  `xauth`, `xclip`, Xvfb, Tesseract with English and Russian data,
  ImageMagick 7, GTK 3 with WebKitGTK 4.1 for Web and framework windows,
  and GTK 4 with WebKitGTK 6.0 for Hybrid. On Ubuntu 24.04 install both
  `libwebkit2gtk-4.1-0` and `libwebkitgtk-6.0-4`. Check that
  `bwrap --ro-bind / / --die-with-parent true` works as the test user
  inside the isolated network namespace. Set
  `SURFACE_TEST_XVFB` to the absolute Xvfb executable. Studio uses Node,
  Playwright (`SURFACE_PLAYWRIGHT` points to its module) and Chromium
  (`SURFACE_CHROMIUM` can select its executable). Keyring and portal
  tests need a private D-Bus session, GNOME Keyring and the Python
  dependencies of the selected test. The Linux plugin profile uses Zenity
  and `file` for document selection and type checks, and
  `desktop-file-validate` and `gio` for shortcut validation and launch.
  Use an isolated test account.
- **Frameworks:** set `PHP_BIN` and `COMPOSER_BIN` to a PHP CLI and
  Composer PHAR. With npm and the required package sources available,
  run `SURFACE_WEB_FIXTURES="$work/frameworks" bash tests/web-frameworks/prepare.sh`.
  Pass `--web-fixtures "$work/frameworks"` to `--profile frameworks`.
  Install `pdftotext` to check the downloaded report.
- **Android:** `ANDROID_HOME` must contain platform 36, build tools
  36.0.0 and platform tools. Put `adb` on PATH. Use JDK 17 or 21.
  For the offline JVM group, supply the
  [Vaadin android-json JAR](https://repo.maven.apache.org/maven2/com/vaadin/external/google/android-json/0.0.20131108.vaadin1/android-json-0.0.20131108.vaadin1.jar)
  with SHA-256 `dfb7bae2f404cfe0b72b4d23944698cb716b7665171812a0a4d0f5926c0fac79`.
  The runner verifies it and uses ZXing 3.5.3 from the installed SDK.
  `--profile jvm --package admob` only needs the JDK and the kit.
  For Maven dependencies set `GRADLE` to Gradle 8.14.5 and use a populated
  `GRADLE_USER_HOME`. For GUI tests provision KVM and run
  `bash tests/setup-android-emulator.sh` once with the accepted SDK licenses
  and API 35 Google APIs x86_64 image available. This can download missing
  packages to the test SDK. The runner copies only AVD hardware settings
  and creates a disposable disk. Serial `emulator-5560` and ADB port
  `5038` are reserved inside the namespace. Install `qrencode`, `zbarimg`,
  ImageMagick, PHP and Tesseract for QR and screen checks. Use
  `SURFACE_ANDROID_RAM_MB=1536` for a small guest. Leave host memory for
  the emulator, software rendering and the desktop.
- **Windows:** put PowerShell 7 (`pwsh`) on PATH. For Wine add
  `--wine-php /path/to/php-8.5.12-nts-x64 --wine-redist /path/to/VC_redist.x64.exe`
  and `--assets /path/to/cross-build`. The test uses PHP FFI, a temporary
  prefix and the pinned Microsoft 14.44.35211.0 redistributable. On a
  Windows x64 test system run `tests/windows-kit.ps1 -Release <kit>
  -Work <new-directory> -Runtime` from PowerShell 7. This verifies a local
  plugin update and exports three apps. With the SDK, source project and
  release moved away, expect six successful process runs in `runtime.json`:
  counter, Device and four Secure Storage scenarios. The latter use DPAPI
  and a synthetic record under the test directory, checking app ID isolation,
  restart, deletion and the empty state.
- **Apple:** build GNUstep once using `python3 tests/build-objc-mocks.py
  /path/to/new-work --download -j 1` or provide the pinned tarballs via
  `--cache`. Use a simple path without spaces for that build. Pass
  `--objc-prefix /path/to/new-work/prefix` to the profile. Install clang,
  CMake, GNU Make, lld or gold, ImageMagick and the selected framework
  test dependencies. The profile exercises package sources installed
  from the chosen catalog. It gives no native Apple runtime coverage.
  On a Mac with Xcode and an installed iOS 17+ iPhone runtime run
  `bash tests/ios-probes.sh --report /path/to/new-results.json`. This
  compiles ten local plugin implementations, creates a new simulator,
  tests a synthetic location before and after revoking and restoring
  permission, and checks Keychain data across three launches. The runner
  removes only its own simulator. Expect three `PASS` lines. To select
  installed package sources use `--plugins /path/to/vendor/surfacephp`.
  `--check-sources` checks the local input set without starting Xcode.
  On macOS run `python3 tests/macos-probes.py --report /path/to/new-mac.json`
  to compile and ad hoc sign 11 local Objective-C libraries one at a time.
  Each runs in a new process with a main run loop, a worker thread, ABI 1,
  handle ownership, malformed input, negative operations and shutdown checks
  where supported. This includes availability and network status, without
  opening a camera, submitting a biometric prompt or sharing content.
  Expect one `abi PASS` line per library. Add `--package secure-storage
  --keychain` **only in a disposable macOS test account** to create, read
  across processes, isolate, and delete a synthetic Keychain entry under a
  random test service. Check the `cleanup` result in the JSON. The report
  names the service for manual cleanup if the host is forcibly interrupted.
  The macOS runner also accepts `--plugins` and `--check-sources`.
  In the local kit use `checks/` in place of `tests/` for the two native
  Apple probes and the Windows script. Without `--plugins` the exported
  Apple scripts verify `catalog/catalog.json`, package pins and archive
  hashes against `versions.json`, then stage native sources under a
  temporary directory. Use Python 3.11+ and only run trusted kits.

### Comparing two Linux builds

Use the same checkout of the tests, OS, X server and resource limits for
both SDKs. Specify a new directory for each run:

```sh
SURFACE_SDK=/path/to/baseline/surface bash tests/loopback-only.sh php tests/linux-metrics.php /tmp/surface-before 3
SURFACE_SDK=/path/to/candidate/surface bash tests/loopback-only.sh php tests/linux-metrics.php /tmp/surface-after 3
python3 tests/compare-linux-metrics.py /tmp/surface-{before,after}/metrics.json --report /tmp/surface-compare.json
```

The probe clicks the counter, checks the text after each edit, removes the
project and launches a new process per sample. It measures time to window
mapping, edit to PHP execution, idle CPU over five seconds and memory from
`/proc`. Filesystem caches remain enabled. Sizes are logical bytes for two
standalone exports and the six listed runtime binaries. The script rejects
unmatched environments, sample counts or incorrect medians. Idle CPU
changes are in percentage points. Keep Xvfb and Xwayland results separate.

### Supplemental test drivers

Use only a trusted local driver. It executes code with the test account's
permissions. `--catalog` alone adds packages to the regular build checks.
`--fixtures` accepts synthetic mobile configuration. To run corresponding
functional checks, use `--profile additional --extra-suite /path/to/driver.py
--catalog /path/to/catalog`. The Python driver receives the installed CLI,
catalog and new report directory, then repeated `--platform` and `--package`
arguments. For Apple targets it also receives `--installed` pointing to
the verified `vendor/surfacephp` tree and `--objc-prefix` if supplied.
Write `results.json` with a nonempty `cases` object. Each case
needs `status` and `packages`, plus `reason` for exclusions and failures.
Cover every selected package. Exit nonzero for failures or blocked checks.
Keep these reports and supplemental inputs outside the distributable kit.

## Reading the result

`results.json` contains hashes, environment, expectations, command exit
codes and counts. A running case starts as `NOT_RUN`. Functional logs
are written under `profiles/` as each command runs. A timeout terminates
the isolated process group and retains partial output with its SHA-256.
Exit 0 allows `PASS` and justified `N/A`; `BLOCKED`, `FAIL` and unfinished
cases need attention. Invalid arguments or an existing report directory
return 2. Never combine a partial report with a later run as one pass.
Check `level` and the case description: mocks, configuration checks,
Wine and emulator results have different coverage. Retest changed
packages against a fresh catalog and keep the matching SDK and hashes.
