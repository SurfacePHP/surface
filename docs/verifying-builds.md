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

The Android plugin job launches a separate app with ten packages. The
observer checks its installed version, runtime, PHP entry point, provider,
driver and process ID, then measures the bar heights again in the original
screenshots. `Charts::bar()` must show 42/168/84 pixels and the custom
`Charts::plot()` must show 168/84/42, with two pixels of tolerance.
The observer also recounts the line, formula contrast, syntax highlighting
and diff colors from the original images. It checks the values read back
after typing in both editors and the terminal, including the terminal reset.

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
  twice through a temporary handler. Check AppImage, pacman, DEB, RPM and
  Flatpak signatures, reject tampered packages and run the Flatpak sandbox.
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
