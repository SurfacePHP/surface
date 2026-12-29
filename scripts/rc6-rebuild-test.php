<?php

declare(strict_types=1);

require_once __DIR__ . '/rc6-rebuild.php';
require_once ROOT . '/tests/rc-support.php';

$work = workspace('rc6-rebuild');
foreach (['linux-x64' => 'linux-sdk', 'macos-arm64' => 'macos-native-smoke', 'windows-x64' => 'windows-sdk'] as $target => $sdk) {
    $inputs = [$sdk, 'rc-catalog'];
    if ($target === 'linux-x64') {
        array_push($inputs, 'rc-installed-desktop', 'rc-installed-android');
    }
    ensure(rebuildInputs($target) === $inputs, 'Incorrect offline dependencies');
    $base = rcIdentity('1.0.0-rc.6', $target);
    $entries = ['README.md' => new RcKitText("Replay $target\n")];
    $files = rcKitHashes($entries, new RcStream());
    $archive = rcKitArchive($work, $base, $entries, $files);
    $result = compact('files', 'archive');
    $json = testReportJson(compact('target', 'result'));
    $pin = (object) ['archive' => $archive['sha256'], 'checksums' => $archive['checksums'], 'report' => hash('sha256', $json)];
    rebuildMatch($result, $pin, $json);
    foreach (['archive', 'checksums', 'report'] as $key) {
        rcRefuse(fn() => rebuildMatch($result, rcChange($pin, [$key => str_repeat('0', 64)]), $json), 'Different');
    }
    rcRefuse(fn() => rebuildMatch(['files' => ['README.md' => hash('sha256', 'other')]] + $result, $pin, $json), 'checksums');
    rcRefuse(fn() => rebuildMatch($result, $pin, $json . "\n"), 'report');
}
rcRefuse(fn() => rebuildInputs('linux-arm64'), 'Invalid replay target');
echo "Kit replay: 3 platforms, 16 invalid inputs rejected\n";
