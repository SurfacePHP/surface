# Checking a SurfacePHP build

Use a clean checkout on `ci/v1-integration` or the exact branch matching the
candidate version in `scripts/component-versions.json`. The integrated build
keeps the SDK compatibility version and carries its own `integration-commit`
marker. Its archive name, report and release index identify the commit.
The public release assembler rejects these archives. Keep them out of any
update channel.

## Check the source and six runs

On a Linux host with Git, PHP 8.5, ZIP, jq and the GitHub CLI, run:

```bash
set -euo pipefail
branch=$(git branch --show-current)
sha=$(git rev-parse HEAD)
tree=$(git rev-parse 'HEAD^{tree}')
php scripts/rc-source.php "$branch"
php tests/verify-build.php
work=$(mktemp -d)
TZ=UTC php -d date.timezone=UTC scripts/package-catalog.php "$work/catalog" --dev-client tools/local-dev-client
catalog=$(sha256sum "$work/catalog/catalog.json" | cut -d' ' -f1)
gh run list --repo SurfacePHP/surface --commit "$sha"
```

Record the numeric IDs of the PHP, SDK and plugin workflows triggered by the
push as `PHP_RUN`, `SDK_RUN` and `PLUGINS_RUN`. Use the same branch and SHA
for the three extra checks below. The installed profiles require a successful
Linux SDK job and its original `linux-sdk` artifact.
Start the profiles as soon as that job succeeds, while the remaining SDK
jobs finish. The ten profiles can run concurrently on separate Linux hosts.
The Android plugin suite goes first when capacity is limited.

The iOS archive check, observer, offline replay and installation checks opt
in to higher I/O limits on GitHub-hosted runners in the public repository:
32 MiB/s for extraction and 96 MiB/s for downloads and hashing. Local defaults
remain 1 and 3 MiB/s. Both paths check the same sizes, hashes and file
inventories. The SDK run records the iPhone and iPad tests separately from
archive verification. Both steps must pass. The observer checks the uploaded
apps and screenshots again and compares `ios-verified.json` byte for byte.

```bash
repo=SurfacePHP/surface
gh workflow run android-native.yml -R "$repo" --ref "$branch" -f surface_go=true -f plugin_checks=true
gh workflow run native-sdk.yml -R "$repo" --ref "$branch" -f platform=web-probes
gh workflow run desktop-probes.yml -R "$repo" --ref "$branch" -f candidate_run="$SDK_RUN"
```

Record these IDs as `GO_RUN`, `WEB_RUN` and `PROFILES_RUN`. Once all six
runs have passed, dispatch the independent observer. Use JSON numbers for
the IDs. Check that the branch has not moved.

```bash
inputs=$(jq -cn --arg sha "$sha" --arg tree "$tree" --arg catalog "$catalog" \
  --argjson php "$PHP_RUN" --argjson sdk "$SDK_RUN" --argjson plugins "$PLUGINS_RUN" \
  --argjson go "$GO_RUN" --argjson web "$WEB_RUN" --argjson profiles "$PROFILES_RUN" \
  '{sha:$sha,tree:$tree,catalog:$catalog,php:$php,sdk:$sdk,plugins:$plugins,go:$go,web:$web,profiles:$profiles}')
gh workflow run desktop-probes.yml -R "$repo" --ref "$branch" -f verify_runs="$inputs"
```

The observer requires 38 successful jobs. It traces copies made by partial
reruns to the original runner, checks upload logs and SHA-256 digests, then
validates package contents and observations. For Android, it checks the
35 APK builds against the SDK's two runtime architectures and the package
manifests. It matches the six emulator cases to their five APKs, verifies
the screen captures by OCR and checks six fold/unfold cycles, the process
IDs and the restored display setting. A failed attempt remains in the
workflow history. Download reports before the uploads expire.

Both mobile package jobs run a separate media application after the two
persistence launches. They compare all 50 installed packages against the
producer ZIPs before replacing the PHP entry point. The `plugins` observer
binds the media upload to that same job and checks the catalogs, application
hash, callback log, synthetic JPEG and 7,648 decoded pixels across eight EXIF
orientations. An invalid JPEG and out-of-bounds crops must be rejected.
Run `php tests/verify-media.php` with GD and ZIP for the offline fixtures.

The Android emulator also denies and grants microphone access, records,
pauses, resumes, stops and cancels, including a return from the background.
The runner decodes the saved mono AAC file with FFmpeg and reports its hash,
frame count and sample count. Recordings stay on the disposable machine.
The test opens two different single-page PDFs, checks each preview in two
consecutive captures and presses Back. It never submits a print job.
This covers the emulator audio path and print cancellation. Device audio,
completed printing and the corresponding iOS operations need separate checks.

The SDK source job exports the two pinned Git trees, applies the Studio
changes, restores all 89 source archives and rebuilds all 85 Composer ZIPs
with only loopback networking. The `sources` observer repeats this with the
uploaded catalog. It compares the manifest and `SHA256SUMS` digests to the
two lines printed by the original source job. To reproduce the first check
on Linux, use a separate clean Studio checkout at `scripts/studio-revision`,
the catalog built above and an installed Rust toolchain:

```bash
TZ=UTC bash tests/loopback-only.sh php -d date.timezone=UTC \
  tests/restore-build.php "$sha" "$branch" "$work" /path/to/studio
```

The Android plugin job launches a separate app with ten packages. The
observer checks its installed version, runtime, PHP entry point, provider,
driver and process ID, then measures the bar heights again in the original
screenshots. `Charts::bar()` must show 42/168/84 pixels and the custom
`Charts::plot()` must show 168/84/42, with two pixels of tolerance.
The observer also recounts the line, formula contrast, syntax highlighting
and diff colors from the original images. It checks the values read back
after typing in both editors and the terminal, including the terminal reset.
Each word is sent once. Before typing, the driver waits for at least three
matching positive Android input IDs for this app, distinct from the IDs of
the previous fields. The observer checks every sample in `focus-0.json`
through `focus-2.json` and verifies that the driver stopped at the first
valid connection. It checks each code edit, rich text revision, terminal
character and emoji callback against the synthetic app's readback.
Run `php tests/android-keyboard.php` to check the hand-off parser locally.

Before uploading, the two plugin jobs run `php tests/profile-captures.php`
with `plugins` or `android-plugins` in the producing checkout. This reads
the screenshots, callbacks and installed SDK again. The independent
observer repeats the checks from the original uploads on another runner.

On the disposable Android 15 emulator, the contacts test saves one
synthetic contact, picks it again and reads its name and phone number in
PHP. The compact editor covers the lower part of the 1080 × 2400 display.
The driver and observer each read the heading, name and number from that
sheet (word centers at y ≥ 1152). The caller can still show `Pending` above
it. The agenda must display June 2030. The calendar test sends one INSERT
to the system handler. The observer matches the focused activity on both
sides of each screenshot with its text. `account-required`,
`account-unreachable` and `no-calendars` record unavailable states.
`account-unreachable` requires the Google account setup error activity
and either the full server communication error or the full offline message
ending in “Try again or connect to another Wi-Fi network.” None confirms a saved event.
The test does not sign in. A separate local provider checks CalendarContract
after cancellation (zero rows) and after saving (one `Surface Meeting`
starting one hour after the request and lasting 30 minutes). Run
`php tests/calendar-window.php` for the window and transition fixtures.

On Linux the Files test uses an isolated GTK picker. It waits for both
filenames in the new directory and checks both highlighted rows before
submitting. A separate single-file selection exercises the partial result.
The observer reads the original picker and app screenshots, checks the
content digests, compares all 31 log entries, and verifies cancellation,
the MIME, count and size errors, and a successful retry. Run
`php tests/document-rows.php` for the row and selection fixtures.

The three desktop exports and the iPhone Simulator also exercise seven NSH
packages. Each report separates the eleven PHP views, six injected events
and seven invalid inputs from the eleven native responses, including editor
readback and terminal reset. The local `php tests/installed-components.php`
fixture simulates the transport. Only the installed application jobs exercise
the native engine.

## Rehearse the verified desktop kits

Record the successful seven-job observer run as `VERIFY_RUN`. Keep the exact
commit checked out and use the same six IDs and digests in `inputs`:

```bash
test "$(gh api "repos/$repo/git/ref/heads/$branch" --jq .object.sha)" = "$sha"
gh workflow run desktop-probes.yml -R "$repo" --ref "$branch" \
  -f verify_runs="$inputs" -f kit_run="$VERIFY_RUN"
```

Each disposable runner checks the original job, a digest of the observer
inputs, the upload log, both ZIP layers, the report, producer receipts,
component versions and every file in `SHA256SUMS`. The installation steps
run without the GitHub API token. Keep each `rehearsed-*` artifact with the
matching `verified-*` artifact and workflow logs. An upload from a failed
job is diagnostic evidence only.

- Linux: install from the guide with only loopback networking, run Studio,
  build an APK, test keyboard shortcuts and observe four URI deliveries
  twice through a temporary handler. Both launches share the application
  profile. Each gets a fresh D-Bus session and runtime directory so an
  OpenURI portal cannot reuse the previous launch's receipt directory.
  Check AppImage, pacman, DEB, RPM and
  Flatpak signatures, reject tampered packages and run the Flatpak sandbox.
  Preserve `Selected packages/results.json` with `SURFACE_VERIFY_REPORT`.
  Check the twelve results for empty, Clipboard, Files and combined projects,
  including the commands, native libraries and removal. Verify that existing,
  relative, linked and in-kit destinations leave the report and kit untouched.
- Windows: run the seven portable checks and install, activate, upgrade
  and remove an MSIX. The VM creates and removes a temporary certificate.
- Apple Silicon: run the documented desktop and iOS Simulator probes, then
  install, launch, upgrade and remove a test PKG. The app uses ad hoc signing.
- Windows and macOS: move the project, SDK and kit, then confirm the app's
  metadata, persisted data and two browser requests on loopback.

These tests do not provide production code signing or Apple notarization.
The PKG and MSIX tests are restricted to disposable GitHub-hosted runners.

Once all three jobs pass, set `REHEARSAL_RUN` to that workflow's run ID.
Check their uploads on a fourth machine with the same producer IDs:

```bash
gh workflow run desktop-probes.yml -R "$repo" --ref "$branch" \
  -f verify_runs="$inputs" -f kit_run="$VERIFY_RUN" -f rehearsal_run="$REHEARSAL_RUN"
```

Keep `confirmation.json` and the SHA-256 printed after `PASS three clean
installations`. This check reads the original logs, the exact report files
and the shortcut screenshots. It compares the observed application metadata,
runtime hashes, URI deliveries, installer receipts and cleanup results with
the verified kit for each platform.

On Linux with ImageMagick, `php tests/kit-observations.php` exercises the
checks with synthetic uploads, damaged reports and changed screenshot pixels.
Keep these fixtures separate from the results of the three installations.

## Rebuild a verified kit offline

Keep the target report, its independently recorded SHA-256 from the
`PASS <target>` log line and all `*-receipt.json` files together. In a
separate cache, save **original Actions ZIPs** named by their digest,
including the ZIP containing `catalog.tar`. The SDK archives inside these
files have different digests. For example:

```bash
target=linux-x64
report="$work/reports/$target.json"
cache="$work/originals"
mkdir "$cache"
echo "$REPORT_SHA  $report" | sha256sum -c -
jq -r '.result.origins[] | [.artifact.id, (.artifact.digest | sub("^sha256:";""))] | @tsv' "$report" |
while IFS=$'\t' read -r id hash; do
    [[ $id =~ ^[1-9][0-9]*$ && $hash =~ ^[a-f0-9]{64}$ ]]
    gh api --allow-escape-sequences "repos/SurfacePHP/surface/actions/artifacts/$id/zip" > "$cache/$hash.zip"
    echo "$hash  $cache/$hash.zip" | sha256sum -c -
done
env -u GH_TOKEN -u GITHUB_TOKEN TZ=UTC bash tests/loopback-only.sh \
    php -d date.timezone=UTC scripts/verify-rebuild.php "$report" "$REPORT_SHA" "$cache" "$work/replay"
```

Use a fresh destination and a Linux host that permits network namespaces.
The replay verifies each original ZIP, its extraction and receipt, then
compares the archive hash, `SHA256SUMS` and the entire regenerated JSON
report. CI additionally compares both ZIP files byte for byte. No application
or PHP code from a downloaded artifact runs during replay.
