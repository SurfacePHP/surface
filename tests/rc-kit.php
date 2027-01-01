<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/rc-kit.php';

$work = workspace('rc-kit');
$version = readJson(ROOT . '/scripts/component-versions.json')->sdk;
$base = rcIdentity($version, 'linux-x64');
$file = "$work/launcher";
file_put_contents($file, "#!/bin/sh\nexit 0\n");
$entries = [
    'catalog/catalog.json' => new RcKitText('{}'),
    'start-studio.sh' => $file,
    'README.md' => new RcKitText('test'),
];
$first = rcKitArchive("$work/first", $base, $entries);
chmod($file, 0711);
$second = rcKitArchive("$work/second", $base, array_reverse($entries));
ensure($first === $second && $first['files'] === 4, 'Non-reproducible kit');
$path = "$work/first/$base.zip";
$zip = apkFile($path);
$manifest = $zip->getFromName("$base/SHA256SUMS");
$budget = new RcStream();
$expected = rcKitHashes($entries, $budget);
ensure(
    rcKitSums($expected) === $manifest && $first['checksums'] === hash('sha256', $manifest),
    'Different kit checksums',
);
foreach (['start-studio.sh' => 0100755, 'README.md' => 0100644] as $name => $mode) {
    ensure(
        $zip->getExternalAttributesName("$base/$name", $os, $attrs)
        && $os === ZipArchive::OPSYS_UNIX
        && ($attrs >> 16) === $mode,
        "Wrong kit mode: $name",
    );
}
$zip->close();
rcRefuse(fn() => rcKitArchive("$work/first", $base, $entries), 'fresh destination');
ensure(rcIdentity('1.0.0', 'linux-x64') === 'SurfacePHP-1.0.0-linux-x64', 'Wrong stable name');
foreach (['1.0.1', '1.0.0-rc.02', '1.0.0-rc.100', "1.0.0-rc.2\n", 'v1.0.0-rc.2', 'main'] as $bad) {
    rcRefuse(fn() => rcIdentity($bad, 'linux-x64'));
    rcRefuse(fn() => rcKitArchive($work, "SurfacePHP-$bad-linux-x64", $entries));
}
rcRefuse(fn() => rcIdentity($version, 'macos-x64'));
foreach ([
    '../file',
    '/root',
    'a/./b',
    'a\\b',
    'SDK/.env',
    'extra.log',
    'client.apk',
    'release.keystore',
    'foo/ID_rsa',
    'a/NUL.txt',
    'NUL',
    'x/LPT1',
    'name*',
    'a:stream',
    'README.MD',
    'rEaDme.md/test',
    '.surface/plugin',
    'SHA256SUMS',
    'sha256SUMS',
    'SHa256sums/foo',
    'secret.pem',
    'logs/ß',
    'C:/absolute',
] as $key) {
    rcRefuse(fn() => rcKitArchive($work, $base, $entries + [$key => new RcKitText('wrong')]));
}
symlink($file, "$work/alias");
rcRefuse(fn() => rcKitArchive($work, $base, $entries + ['alias' => "$work/alias"]));
$out = "$work/changed";
rcRefuse(fn() => rcKitArchive(
    $out,
    $base,
    ['README.md' => new RcKitText('altered')] + $entries,
    $expected,
), 'changed after verification');
ensure(!file_exists("$out/$base.zip"), 'Exposed mismatched output');
$change = static function ($entries, $budget) use ($file) {
    $result = rcKitHashes($entries, $budget);
    file_put_contents($file, "#!/bin/sh\nexit 1\n");
    return $result;
};
rcRefuse(fn() => rcKitArchive($out, $base, $entries, $expected, hash: $change), 'Changed kit');
ensure(scandir($out) === ['.', '..'], 'Leaked partial kit');
rcRefuse(fn() => rcVerifyKit($path, $base, ['README.md' => str_repeat('c', 64)] + $expected, $budget));
$zip = new ZipArchive();
ensure(
    $zip->open($path) === true && $zip->addFromString("$base/unexpected", 'extra') && $zip->close(),
    'Cannot corrupt kit',
);
rcRefuse(fn() => rcVerifyKit($path, $base, $expected, $budget), 'inventory');
foreach (array_keys(RC_TARGETS) as $target) {
    $docs = rcKitNames(rcKitDocuments($target));
    $entries = array_map(static fn($path) => ROOT . "/$path", $docs) + rcGuideEntries();
    ensure(rcGuideLinks($entries) >= 50, 'Incomplete local link checks');
    foreach (RC_GUIDES as $guide) {
        $broken = $entries;
        unset($broken[$guide]);
        rcRefuse(fn() => rcGuideLinks($broken), 'Missing kit link');
    }
    $broken = $entries;
    $broken['docs/plugin-platforms.md'] = new RcKitText("# Platform plugins\n");
    rcRefuse(fn() => rcGuideLinks($broken), 'Missing kit heading');
    $broken = $entries;
    $broken['START-HERE.md'] = new RcKitText('[Escape](../docs/plugins.md)');
    rcRefuse(fn() => rcGuideLinks($broken), 'Link outside kit');
    ensure(
        isset($docs['START-HERE.md'])
        && array_all($docs, fn($file) => is_file(ROOT . "/$file"))
        && isset($docs['verify.sh']) === ($target === 'linux-x64')
        && isset($docs['checks/windows-kit.ps1']) === ($target === 'windows-x64')
        && isset($docs['checks/ios-probes.php']) === ($target === 'macos-arm64'),
        "Missing kit sources: $target",
    );
    $start = file_get_contents(ROOT . '/' . $docs['START-HERE.md']);
    $index = file_get_contents(ROOT . '/' . $docs['packages/README.md']);
    foreach (readJson(ROOT . '/' . $docs['packages/versions.json']) as $dir => $_) {
        ensure(
            isset($docs["$dir/README.md"]) && str_contains($index, '(' . basename($dir) . '/)'),
            "Missing package guide: $dir",
        );
    }
    foreach (['docs/release-1.0.0.md', 'docs/migration-1.0.md', 'docs/compatibility.md'] as $key) {
        ensure(
            str_contains($start, "($key)")
            && $docs[$key] === $key
            && str_contains(file_get_contents(ROOT . "/$key"), 'wiki/Native-API.md#moving-from-nsh-0101-to-0111')
            && str_contains(file_get_contents(ROOT . "/$key"), 'wiki/Native-API.md#moving-from-nsh-0111-to-0120'),
            "Missing migration: $key",
        );
    }
    $native = file_get_contents(ROOT . '/' . $docs['docs/wiki/Native-API.md']);
    $example = 'examples/nsh-shortcut';
    $command = $target === 'windows-x64' ? "run ./$example" : "run $example";
    $end = $target === 'linux-x64' ? "\n" : '`';
    ensure(
        str_contains($native, '### Moving from NSH 0.10.1 to 0.11.1')
        && str_contains($native, '### Moving from NSH 0.11.1 to 0.12.0')
        && str_contains($native, "run $example`")
        && str_contains(str_replace('\\', '/', $start), $command . $end)
        && str_contains(file_get_contents(ROOT . '/' . $docs["$example/app.php"]), 'ShortcutInput'),
        'Missing example',
    );
}
$source = (object) [
    'sha' => str_repeat('1', 40),
    'tree' => str_repeat('2', 40),
    'version' => $version,
    'branch' => $version === '1.0.0' ? 'release/1.0.0' : "ci/rc/$version",
];
$entry = rcChange($source, ['job' => new stdClass(), 'artifact' => new stdClass()]);
$integration = rcChange($source, ['branch' => 'ci/v1-integration', 'version' => "integration-$source->sha"]);
rcRefuse(fn() => rcIdentity($integration->version, 'linux-x64'));
rcRefuse(fn() => rcPrepareKit($work, $integration, 'linux-x64', 42, []), 'exact RC branch');
$pin = str_repeat('a', 64);
$verify = static function (...$args) use ($work, $source, $entry, $pin) {
    ensure($args === ["$work/rc-catalog", 'rc-catalog', $source->sha, $pin, $source->tree, 123], 'Wrong receipt scope');
    return $entry;
};
$receipts = fn($pins) => rcKitReceipts($work, $source, 123, $pins, ['rc-catalog'], $verify);
$pins = ['rc-catalog' => $pin];
ensure($receipts($pins)[0] === ['rc-catalog' => "$work/rc-catalog/data"], 'Different catalog');
foreach ([[], $pins + ['unknown' => $pin], ['rc-catalog' => 'no']] as $bad) {
    rcRefuse(fn() => $receipts($bad));
}
$entry->branch = 'main';
rcRefuse(fn() => $receipts($pins), 'Different version or branch');
echo "PASS: reproducible offline kit, documentation, metadata, substitution, input changes and receipt scope\n";
