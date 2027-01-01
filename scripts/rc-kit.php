<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-delivery.php';
require_once __DIR__ . '/rc-checks.php';
require_once __DIR__ . '/rc-guides.php';

const RC_KIT_CHECKS = [
    'linux-x64' => ['acceptance.php', 'acceptance-process.php', 'acceptance-android.php', 'android-libraries.php',
        'package-abi.php', 'runtime/package/app.php', 'local-release.php', 'process.php'],
    'windows-x64' => ['windows-kit.ps1', 'runtime/secure-storage/app.php'],
    'macos-arm64' => ['apple-probe-sources.php', 'macos-probes.m', 'macos-probes.php', 'ios-probes.m',
        'ios-probes.php', 'ios-simulator.php', 'process.php'],
];

function rcIdentity(string $version, string $target): string
{
    ensure(isset(RC_TARGETS[$target]) && preg_match('/^1\.0\.0(?:-rc\.[1-9][0-9]?)?$/D', $version), 'Expected a release platform');
    return "SurfacePHP-$version-$target";
}

function rcKitDocuments(string $target): array
{
    $docs = ['START-HERE.md' => "scripts/local-kit/$target.md"];
    foreach (RC_KIT_CHECKS[$target] as $key) {
        $docs["checks/$key"] = "tests/$key";
    }
    foreach (['LICENSE', 'NSH-LICENSE', 'docs/release-1.0.0.md', 'docs/migration-1.0.md', 'docs/compatibility.md',
        'docs/wiki/Native-API.md', 'examples/nsh-shortcut/app.php', 'packages/versions.json', 'packages/README.md'] as $key) {
        $docs[$key] = $key;
    }
    foreach (inTreePlugins() as $slug => $_) {
        $key = "packages/$slug/README.md";
        $docs[$key] = $key;
    }
    if ($target !== 'windows-x64') {
        $docs['scripts/cli.php'] = 'scripts/cli.php';
        $docs['scripts/build.php'] = 'scripts/build.php';
    }
    if ($target === 'linux-x64') {
        $docs['verify.sh'] = 'scripts/local-kit/verify.sh';
        foreach (['android-version', 'rc-archive', 'restore-source', 'source-policy'] as $script) {
            $docs["scripts/$script.php"] = "scripts/$script.php";
        }
    }
    if ($target === 'macos-arm64') {
        foreach (['h', 'm'] as $ext) {
            $key = "platform/apple/plugins/SurfaceApplePlugin.$ext";
            $docs[$key] = $key;
        }
    }
    return $docs;
}

function rcKitNames(array $entries): array
{
    ensure($entries !== [], 'Empty kit');
    $seen = ['sha256sums' => true];
    foreach ($entries as $name => $_) {
        rcReleaseName($name);
        $key = strtolower($name);
        ensure(!isset($seen[$key]) && !preg_match('~[^\x20-\x7e]|[<>"|?*]|(?:^|/)(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|/|$)~iD', $name),
            "Unsafe or ambiguous kit name: $name");
        $seen[$key] = true;
    }
    rcCheckParents($seen);
    ksort($entries, SORT_STRING);
    return $entries;
}

// Generated text is kept distinct from paths, including when the contents look like a path.
final readonly class RcKitText
{
    public function __construct(public string $bytes) {}
}

function rcKitHashes(array $entries, RcStream $budget): array
{
    $hashes = [];
    foreach (rcKitNames($entries) as $name => $entry) {
        if ($entry instanceof RcKitText) {
            $hashes[$name] = hash('sha256', $entry->bytes);
        } else {
            ensure(is_file($entry) && !is_link($entry), "Expected a regular kit file: $name");
            $hashes[$name] = $budget->digest($entry);
        }
    }
    return $hashes;
}

function rcKitSums(array $hashes): string
{
    $text = '';
    foreach (rcKitNames($hashes) as $key => $hash) {
        ensure(rcHash($hash), 'Invalid kit checksum');
        $text .= "$hash  $key\n";
    }
    return $text;
}

// Stored ZIP32, Unix permissions, DOS date 1980-01-01, no optional fields or host timestamps.
function rcKitHeaders(string $path, int $size, int $offset, int $crc): array
{
    ensure(strlen($path) <= 65535 && $offset + $size <= RC_LIMIT, 'Oversized kit entry');
    $mode = str_ends_with($path, '.sh') ? 0100755 : 0100644;
    $common = pack('v5V3v2', 20, 0, 0, 0, 33, $crc, $size, $size, strlen($path), 0);
    return ["PK\x03\x04" . $common . $path,
        "PK\x01\x02" . pack('v', 0x0314) . $common . pack('v3V2', 0, 0, 0, $mode << 16, $offset) . $path];
}

function rcKitTail(int $count, int $start, string $directory): string
{
    ensure($count <= 30000 && $start + strlen($directory) + 22 <= RC_LIMIT, 'Oversized kit');
    return $directory . "PK\x05\x06" . pack('v4V2v', 0, 0, $count, $count, strlen($directory), $start, 0);
}

function rcVerifyKit(string $path, string $base, array $hashes, RcStream $budget): array
{
    ensure(is_file($path) && !is_link($path) && filesize($path) > 0 && filesize($path) <= RC_LIMIT, 'Invalid kit archive');
    $manifest = rcKitSums($hashes);
    $hashes['SHA256SUMS'] = $checksums = hash('sha256', $manifest);
    ksort($hashes, SORT_STRING);
    $zip = apkFile($path);
    $input = fopen($path, 'rb');
    $directory = '';
    $index = 0;
    try {
        ensure($zip->numFiles === count($hashes), 'Wrong kit inventory');
        foreach ($hashes as $name => $hash) {
            $item = $zip->statIndex($index);
            ensure($item['name'] === "$base/$name", 'Wrong kit order');
            [$header, $record] = rcKitHeaders($item['name'], $item['size'], ftell($input), $item['crc']);
            ensure($budget->read($input, strlen($header)) === $header && fseek($input, $item['size'], SEEK_CUR) === 0,
                "Unexpected kit metadata: $name");
            ensure(rcZipDigest($zip, $index++, $budget) === $hash, "Changed kit file: $name");
            $directory .= $record;
        }
        $end = rcKitTail($index, ftell($input), $directory);
        ensure($budget->read($input, strlen($end)) === $end && ftell($input) === filesize($path), 'Unexpected kit directory');
    } finally {
        fclose($input);
        $zip->close();
    }
    checkSourceZip($path, pace: $budget->pace(...));
    return ['name' => "$base.zip", 'bytes' => filesize($path), 'sha256' => $budget->digest($path),
        'files' => $index, 'checksums' => $checksums];
}

function rcWriteKit($output, string $bytes): void
{
    ensure(fwrite($output, $bytes) === strlen($bytes), 'Incomplete kit write');
}

function rcKitStage(string $path, string $base, array $entries, RcStream $budget): void
{
    $output = fopen($path, 'xb');
    $directory = '';
    ksort($entries, SORT_STRING);
    try {
        foreach ($entries as $name => $entry) {
            $text = $entry instanceof RcKitText;
            $offset = ftell($output);
            $size = $text ? strlen($entry->bytes) : filesize($entry);
            $crc = hash_init('crc32b');
            $key = "$base/$name";
            rcWriteKit($output, rcKitHeaders($key, $size, $offset, 0)[0]);
            if ($text) {
                hash_update($crc, $entry->bytes);
                $budget->pace($size);
                rcWriteKit($output, $entry->bytes);
            } else {
                ensure(is_file($entry) && !is_link($entry), 'Changed kit file type');
                $input = fopen($entry, 'rb');
                try {
                    for ($left = $size; $left > 0; $left -= strlen($chunk)) {
                        $chunk = $budget->read($input, min($left, 65536));
                        hash_update($crc, $chunk);
                        rcWriteKit($output, $chunk);
                    }
                    ensure(fread($input, 1) === '', "Changed kit file: $name");
                } finally {
                    fclose($input);
                }
            }
            [$header, $record] = rcKitHeaders($key, $size, $offset, hexdec(hash_final($crc)));
            $directory .= $record;
            ensure(fseek($output, $offset) === 0, 'Cannot rewind kit');
            rcWriteKit($output, $header);
            ensure(fseek($output, 0, SEEK_END) === 0, 'Cannot append kit');
        }
        rcWriteKit($output, rcKitTail(count($entries), ftell($output), $directory));
    } finally {
        fclose($output);
    }
}

function rcKitArchive(string $output, string $base, array $entries, ?array $prepared = null, int $rate = 3, ?callable $hash = null): array
{
    ensure((bool) preg_match('/^SurfacePHP-1\.0\.0(?:-rc\.[1-9][0-9]?)?-(linux-x64|windows-x64|macos-arm64)$/D', $base),
        'Invalid candidate archive name');
    ensure(!isset($entries['INTEGRATION-ONLY.txt']), 'Integration kits cannot be released');
    return writeVerifiedKit($output, $base, $entries, $prepared, $rate, $hash ?? rcKitHashes(...));
}

function integrationKitArchive(string $output, string $sha, string $target, array $entries, array $prepared): array
{
    ensure(isset(RC_TARGETS[$target]) && preg_match('/^[a-f0-9]{40}$/D', $sha)
        && ($entries['INTEGRATION-ONLY.txt'] ?? null) instanceof RcKitText
        && ($entries['versions.json'] ?? null) instanceof RcKitText, 'Expected a marked test kit');
    $versions = json_decode($entries['versions.json']->bytes, flags: JSON_THROW_ON_ERROR);
    ensure($entries['INTEGRATION-ONLY.txt']->bytes === "Test build $sha. Do not distribute or use for updates.\n"
        && $versions->channel === 'integration' && $versions->source->sha === $sha
        && $versions->source->channel === 'integration' && $versions->source->version === "integration-$sha"
        && $versions->source->branch === 'ci/v1-integration' && $versions->source->distributable === false
        && array_keys((array) $versions->platforms) === [$target], 'Different integration kit');
    return writeVerifiedKit($output, "SurfacePHP-integration-$sha-$target", $entries, $prepared, 3, rcKitHashes(...));
}

function writeVerifiedKit(string $output, string $base, array $entries, ?array $prepared, int $rate, callable $hash): array
{
    ensure(preg_match('/^SurfacePHP-(?:1\.0\.0(?:-rc\.[1-9][0-9]?)?|integration-[a-f0-9]{40})-(linux-x64|windows-x64|macos-arm64)$/D', $base)
        && str_starts_with($base, 'SurfacePHP-integration-') === isset($entries['INTEGRATION-ONLY.txt']), 'Invalid kit channel');
    $budget = new RcStream($rate);
    $expected = $hash($entries, $budget);
    ensure($prepared === null || $expected === $prepared, 'Kit inputs changed after verification');
    $entries['SHA256SUMS'] = new RcKitText(rcKitSums($expected));
    $dest = "$output/$base.zip";
    ensure(!file_exists($dest) && !is_link($dest) && !is_link($output), 'Choose a fresh destination');
    directory($output);
    $work = temporary($output, '.kit-');
    try {
        $path = "$work/$base.zip";
        rcKitStage($path, $base, $entries, $budget);
        $result = rcVerifyKit($path, $base, $expected, $budget);
        ensure(link($path, $dest), 'Could not publish local kit');
        return $result;
    } finally {
        removeTree($work);
    }
}

function rcKitReceipts(string $root, object $source, int $run, array $pins, array $required, ?callable $verify = null): array
{
    $verify ??= rcVerifyArtifact(...);
    ksort($pins);
    sort($required);
    ensure($run > 0 && array_keys($pins) === $required && !is_link($root), 'Unexpected artifact set');
    $contents = $origins = [];
    foreach ($pins as $name => $pin) {
        ensure(rcHash($pin), 'Supply a recorded receipt SHA-256');
        $entry = $verify("$root/$name", $name, $source->sha, $pin, $source->tree, $run);
        ensure($entry->version === $source->version && $entry->branch === $source->branch, 'Different version or branch');
        $contents[$name] = "$root/$name/data";
        $origins[$name] = ['artifact' => $entry->artifact, 'job' => $entry->job, 'receipt' => $pin];
    }
    return [$contents, $origins];
}

function rcPrepareKit(string $snapshot, object $source, string $target, int $run, array $roots): array
{
    $pins = readJson(__DIR__ . '/component-versions.json');
    ensure($source->version === validateCandidate($source->branch, $pins, array_keys((array) $pins->plugins))
        && !property_exists($source, 'channel'), 'Expected a release source');
    return prepareVerifiedKit($snapshot, $source, $target, $run, $roots, null);
}

function integrationPrepareKit(string $snapshot, object $source, string $target, int $run, array $roots): array
{
    ensure(integrationPinnedSource($snapshot, $source->sha) == $source, 'Expected exact integration source');
    return prepareVerifiedKit($snapshot, $source, $target, $run, $roots, $source->sha);
}

function prepareVerifiedKit(string $snapshot, object $source, string $target, int $run, array $roots, ?string $integration): array
{
    $platform = $roots[RC_TARGETS[$target]];
    $tested = verifyPlatformBuild($platform, $target, $roots['rc-catalog'], $integration);
    $version = $integration === null ? $source->version : $source->sdk;
    ensure($version === $tested['version'] && $tested['target'] === $target, 'Wrong platform or version');
    $docs = rcKitDocuments($target);
    $sources = [...array_values($docs), ...array_values(rcSourceMap($target)), ...RC_GUIDES, 'scripts/rc-guides.php', 'scripts/component-versions.json',
        'scripts/studio-revision', 'scripts/package-sdk-release.php', 'scripts/studio-catalog.php', 'scripts/studio-formats.patch',
        'scripts/studio-build.php', 'installer/install.sh', 'tests/desktop-probes.php', 'tests/package-abi.php',
        'scripts/rc-desktop.php', 'scripts/desktop-operations.php', 'scripts/rc-components.php', 'tests/desktop-export.ps1',
        'tests/runtime/desktop-info/app.php', 'tests/runtime/desktop-operations/app.php', 'tests/runtime/desktop-components/app.php'];
    if ($target === 'windows-x64') {
        $sources[] = 'installer/install.ps1';
        $prefix = 'platform/windows/installer';
        foreach (['Cargo.toml', 'Cargo.lock', '.cargo/config.toml'] as $key) {
            $sources[] = "$prefix/$key";
        }
        foreach (filesIn(ROOT . "/$prefix") as $name => $path) {
            if (str_ends_with($name, '.rs') && !str_contains("/$name", '/target/')) {
                $sources[] = "$prefix/$name";
            }
        }
    } elseif ($target === 'macos-arm64') {
        array_push($sources, 'platform/macos/stage-ios.php', ...array_keys(iosBuilderSources()));
    } else {
        array_push($sources, 'tests/studio-browser.php', 'tests/studio-browser.mjs', 'tests/linux-app-formats.sh',
            'tests/catalog-baseline.php', 'tests/catalog-upgrade.php', 'tests/ci-installed.sh');
    }
    $pins = readJson(__DIR__ . '/component-versions.json');
    foreach ($pins->plugins as $slug => $_) {
        $sources[] = publicPluginPath($slug) . '/composer.json';
    }
    $inputs = rcVerifyCheckout($snapshot, $source->sha, $sources);
    $result = compact('target', 'source', 'run', 'inputs')
        + array_intersect_key($tested, array_flip(['sdk', 'catalog', 'assets', 'exports', 'executables']));
    $entries = [];
    $expected = $tested['release'];
    foreach ($expected as $name => $_) {
        $entries[$name] = "$platform/release/$name";
    }
    ensure(!array_intersect_key($docs, $entries), 'Metadata would overwrite a tested payload');
    foreach ($docs as $name => $path) {
        $entries[$name] = ROOT . "/$path";
        $expected[$name] = $inputs[$path];
    }
    $budget = new RcStream();
    if ($target === 'linux-x64') {
        $desktop = $roots['rc-installed-desktop'];
        foreach (['device', 'clipboard', 'files'] as $slug) {
            $package = apkFile("$platform/release/catalog/packages/$slug-{$pins->plugins->$slug}.zip");
            $result['exampleFiles'][$slug] = count(apkEntries($package));
            $package->close();
        }
        $result['deviceFiles'] = $result['exampleFiles']['device'];
        $observations = rcInstalledReport('desktop', $source->sha, $platform, $desktop);
        $result['desktop'] = $observations['verified'];
        $demo = $entries['examples/device-linux-x64.zip'] = "$desktop/studio/application.zip";
        $expected['examples/device-linux-x64.zip'] = $result['demo'] = $observations['result']['demo'];
        ensure($budget->digest($demo) === $result['demo'], 'Different Studio demo');
        $zip = apkFile($demo);
        foreach (rcZipMembers($zip) as $name => [$index]) {
            rcReleaseName($name);
            rcZipDigest($zip, $index, $budget);
        }
        $entries['examples/device/app.php'] = new RcKitText($zip->getFromName('Application/app/app.php'));
        $zip->close();
    }
    if ($integration !== null) {
        $entries['INTEGRATION-ONLY.txt'] = new RcKitText("Test build $integration. Do not distribute or use for updates.\n");
    }
    $entries['versions.json'] = new RcKitText(testReportJson((array) $pins + [
        'channel' => $integration === null ? ($version === '1.0.0' ? 'stable' : 'prerelease') : 'integration',
        'target' => '1.0.0', 'abi' => 1, 'studioBase' => trim(file_get_contents(__DIR__ . '/studio-revision')),
        'catalogSha256' => $tested['catalog'], 'source' => (array) $source + ['run' => $run],
        'platforms' => [$target => ['url' => "surface-sdk-$target.zip", 'sha256' => $tested['sdk']]],
    ]));
    rcCompleteGuides($entries, $result);
    $result['files'] = rcKitHashes($entries, $budget);
    foreach (RC_GUIDES as $name) {
        ensure($budget->digest(ROOT . "/$name") === $inputs[$name], "Changed guide input: $name");
        if ($name !== 'docs/plugins.md') {
            $expected[$name] = $inputs[$name];
        }
    }
    ensure(!array_diff_assoc($expected, $result['files']), 'Input changed while preparing kit');
    return [$entries, $result];
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    [$snapshot, $commit, $target, $id, $root, $output] = array_splice($argv, 1, 6);
    $pins = [];
    $opts = [];
    while (count($argv) > 1) {
        [$flag, $value] = array_pad(explode('=', array_splice($argv, 1, 1)[0], 2), 2, null);
        $value ??= array_splice($argv, 1, 1)[0];
        if ($flag === '--receipt') {
            [$name, $digest] = explode('=', $value, 2);
            ensure(!isset($pins[$name]), 'Duplicate receipt');
            $pins[$name] = $digest;
        } else {
            ensure(!isset($opts[$flag]) && in_array($flag, ['--report', '--mib-per-second'], true), 'Unexpected option');
            $opts[$flag] = $value;
        }
    }
    $report = $opts['--report'];
    $run = rcNumber($id);
    $rate = rcNumber($opts['--mib-per-second'] ?? '3');
    ensure($rate <= 3 && !file_exists($report) && !is_link($report), 'Expected a fresh report and rate of 1 to 3 MiB/s');
    $source = rcPinnedSource($snapshot, $commit);
    $base = rcIdentity($source->version, $target);
    $required = [RC_TARGETS[$target], 'rc-catalog'];
    if ($target === 'linux-x64') {
        $required[] = 'rc-installed-desktop';
    }
    [$roots, $origins] = rcKitReceipts($root, $source, $run, $pins, $required);
    [$entries, $result] = rcPrepareKit($snapshot, $source, $target, $run, $roots);
    $result['origins'] = $origins;
    $result['archive'] = rcKitArchive($output, $base, $entries, $result['files'], $rate);
    ensure($result['archive']['checksums'] === hash('sha256', rcKitSums($result['files'])), 'Inputs changed during packaging');
    testReport($report, $result);
    echo json_encode($result['archive'], JSON_THROW_ON_ERROR), "\nKit report SHA-256: ", hash_file('sha256', $report), "\n";
}
