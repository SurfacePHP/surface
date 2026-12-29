# Rebuilding the public RC.6 offline kits

Use two clean checkouts: `ci/rc/1.0.0-rc.6` at
`7068930e4a00845854f5fa986cafa22b4b4514af` and the verifier containing
this file. Keep the verifier outside the candidate. Run from the candidate
root on Linux with PHP 8.5, ZIP, DOM, mbstring, Git and the project build
tools. The verifier adds the corrected shortcut project and offline guides.
The SDK binaries and Composer archives come from run `52613453353`.

Keep the unpacked artifacts and schema 2 receipts together. For example,
`$cache/windows-sdk/receipt.json` describes `$cache/windows-sdk/data/`.
Use the SHA-256 of each receipt recorded when its producing job, upload log
and download were verified. Store those values separately from the cache.
The expected artifact, report, kit and internal checksum digests are in
`rc6-deliveries.json`. The command refuses targets without recorded digests.

| Target | Required receipts |
|---|---|
| `windows-x64` | `windows-sdk`, `rc-catalog` |
| `macos-arm64` | `macos-native-smoke`, `rc-catalog` |
| `linux-x64` | `linux-sdk`, `rc-catalog`, `rc-installed-desktop`, `rc-installed-android` |

### Restoring a cache from saved Actions ZIPs

Save the `verified-rebuild-index-7068930e4a00845854f5fa986cafa22b4b4514af`
artifact and the six original ZIP downloads from run `52613453353` before
they expire. The index contains receipts and hashes, not the SDK binaries.
Check the verifier job's upload digest against your separate trusted record.
Extract that artifact into `$receipts` and use the digest printed by the
job as `PASS rebuild-index` for `$index_sha256`. Keep each original download
intact in `$downloads`, named after its input, for example `rc-catalog.zip`.
Run this from the clean candidate checkout with `jq` and absolute paths.

```sh
set -euo pipefail
index="$receipts/rebuild-index.json"
echo "$index_sha256  $index" | sha256sum --strict -c -
mkdir "$cache"
for name in $(jq -r '.result.inputs | keys[]' "$index"); do
  php "$verifier/scripts/rc6-cache.php" "$index" "$index_sha256" \
    "$name" "$downloads/$name.zip" "$cache"
done
```

Each import checks the receipt, original ZIP, exact version, source tree
and complete extracted inventory. It prints the `NAME=SHA256` argument for
the next command. The catalog is imported once and shared by all targets.
The importer refuses occupied cache slots.

### Building a kit

Example with absolute paths to the verifier, existing cache and empty output
directory, and the two previously recorded receipt hashes:

```sh
TZ=UTC php -d date.timezone=UTC "$verifier/scripts/rc6-rebuild.php" \
  windows-x64 "$cache" "$out" \
  "windows-sdk=$windows_receipt" "rc-catalog=$catalog_receipt"
cd "$out/SurfacePHP-1.0.0-rc.6-windows-x64"
sha256sum --strict -c SHA256SUMS
```

The command works offline. It revalidates the original receipts, SDK,
catalog, installed observations, local documentation links, ZIP headers,
permissions, member hashes and internal `SHA256SUMS`. It compares the new
ZIP and JSON report byte for byte by SHA-256 with the recorded outputs before
moving the result into place. It does not replace prior kits or publish a release.
