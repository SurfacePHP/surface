<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/rc-delivery.php';

$work = workspace('rc-delivery');
$mobile = [];
foreach (RC_MOBILE_RESOURCES as $key => $hash) {
    $mobile["android/assets/$key"] = $hash;
}
rcMobileResources($mobile, 'android/assets/');
foreach ($mobile as $key => $hash) {
    $missing = $mobile;
    unset($missing[$key]);
    rcRefuse(fn() => rcMobileResources($missing, 'android/assets/'));
    $missing[$key] = hash('sha256', $hash);
    rcRefuse(fn() => rcMobileResources($missing, 'android/assets/'));
}
rcRefuse(fn() => rcMobileResources($mobile + ['android/assets/probe-ca.txt' => 'test'], 'android/assets/'));
$path = "$work/sdk.zip";
$input = ['studio/start.php' => 'test data', 'surface' => 'test data'];
rcFixtureZip($path, $input);
$commit = str_repeat('a', 40);
verifySdkChannel(apkFile($path), null);
rcRefuse(fn() => verifySdkChannel(apkFile($path), $commit));
$marked = "$work/integration.zip";
rcFixtureZip($marked, $input + ['integration-commit' => "$commit\n"]);
verifySdkChannel(apkFile($marked), $commit);
rcRefuse(fn() => verifySdkChannel(apkFile($marked), null));
rcRefuse(fn() => verifySdkChannel(apkFile($marked), str_repeat('b', 40)));
rcRefuse(fn() => verifySdkChannel(apkFile($marked), 'HEAD'));
[$hashes, $bytes] = rcArchiveFiles(apkFile($path));
ensure(
    $bytes === 18 && $hashes === array_fill_keys(array_keys($input), hash('sha256', 'test data')),
    'Wrong SDK inventory',
);
mkdir("$work/release");
file_put_contents("$work/release/surface", 'test data');
ensure(rcReleaseFiles("$work/release") === ['surface' => $hashes['surface']], 'Wrong release inventory');
symlink('surface', "$work/release/alias");
rcRefuse(fn() => rcReleaseFiles("$work/release"));
foreach ([
    '/absolute',
    '../escape',
    'surface/app.php',
    'SURFace',
    '.env',
    '.env.local',
    'studio/.git/config',
    'studio/AUTH.json',
    'studio/keys/dev.JKS',
    'project/debug.apk',
    'app/google-services.json',
    'app/GoogleService-Info.plist',
    'unexpected/a.ipa',
    'lib/libsurface_plugin_x.so',
    'windows/surface_plugin_x.dll',
    'plugins/stale',
    'a/./b',
    'packages/old',
    'SURFACE/test',
] as $name) {
    rcFixtureZip($path, ['surface' => 'data', $name => 'test']);
    rcRefuse(fn() => rcArchiveFiles(apkFile($path)));
}
foreach ([0120777, 0010777, 0104777] as $mode) {
    rcFixtureZip($path, ['sdk' => 'test'], $mode);
    rcRefuse(fn() => rcArchiveFiles(apkFile($path)));
}
rcFixtureZip($path, ['surface' => 'test data']);
$zip = new ZipArchive();
ensure(
    $zip->open($path) === true && $zip->setCompressionIndex(0, ZipArchive::CM_STORE) && $zip->close(),
    'Cannot prepare CRC test',
);
$raw = str_replace('test data', 'TEST data', file_get_contents($path), $count);
ensure($count === 1, 'Missing CRC fixture');
file_put_contents($path, $raw);
rcRefuse(fn() => rcArchiveFiles(apkFile($path)));

$archiver = 'platform/apple/archive-ipa.sh';
$file = ROOT . "/$archiver";
$data = file_get_contents($file);
$expected = [$archiver => $file];
foreach ([[], [$data], ['changed'], [$data, $data], [strrev($data)]] as $set) {
    $tar = '';
    foreach ($set as $part) {
        $header = str_pad(
            pack(
                'a100a8a8a8a12a12a8a1',
                $archiver,
                '0000755',
                '0000000',
                '0000000',
                sprintf('%011o', strlen($part)),
                '00000000000',
                '        ',
                '0',
            ),
            512,
            "\0",
        );
        $sum = sprintf("%06o\0 ", array_sum(unpack('C*', $header)));
        $tar .= substr_replace($header, $sum, 148, 8) . $part . str_repeat("\0", (512 - (strlen($part) % 512)) % 512);
    }
    $archive = "$work/builder.tar.gz";
    file_put_contents($archive, gzencode($tar . str_repeat("\0", 1024)));
    if ($set === [$data]) {
        rcBuilder($archive, $expected);
    } else {
        rcRefuse(fn() => rcBuilder($archive, $expected));
    }
}
$base = 'base=' . RC_STUDIO_URL . "0.6.0\nsigned\n";
$pin = hash('sha256', $base);
$body = str_replace('0.6.0', '1.0.0-rc.2', $base);
rcStudioTemplate($body, '1.0.0-rc.2', $pin);
foreach ([
    $base,
    str_replace('signed', 'unchecked', $body),
    $body . $body,
    str_replace('rc.2', 'rc.21', $body),
] as $bad) {
    rcRefuse(fn() => rcStudioTemplate($bad, '1.0.0-rc.2', $pin));
}
foreach ([
    'linux-x64' => 'linux/libsurface_plugin_%d.so',
    'windows-x64' => 'windows/x64/surface_plugin_%d.dll',
    'macos-arm64' => 'macos/arm64/libsurface_plugin_%d.dylib',
] as $target => $pattern) {
    $names = array_map(fn($i) => sprintf($pattern, $i), range(0, 22));
    if ($target === 'linux-x64') {
        array_push(
            $names,
            'android/arm64-v8a/libsurface_plugin_device.so',
            'android/x86_64/libsurface_plugin_device.so',
        );
    }
    $assets = $files = [];
    foreach ($names as $name) {
        $assets[$name] = $files[str_replace('/', '-', $name)] = hash('sha256', $name);
    }
    ensure(rcCompanions($target, $assets, $files) === array_keys($files), 'Wrong native companions');
    foreach ([
        [],
        array_slice($assets, 0, -1),
        $assets + ['other/extra.so' => str_repeat('b', 64)],
        [$names[0] => str_repeat('f', 64)] + $assets,
    ] as $bad) {
        rcRefuse(fn() => rcCompanions($target, $bad, $files));
    }
}
$record = [
    'input' => ['sdk' => str_repeat('d', 64)],
    'profiles' => str_repeat('a', 64),
    'cli' => ['cli' => str_repeat('f', 64)],
];
$args = ['desktop', str_repeat('1', 40), $work, $work];
$check = static function (...$actual) use ($args, $record) {
    ensure($actual === $args, 'Wrong verifier arguments');
    return $record;
};
$path = "$work/verified.json";
testReport($path, $record);
$verify = fn() => rcInstalledReport(...[...$args, $check]);
ensure($verify() === ['verified' => hash_file('sha256', $path), 'result' => $record], 'Wrong installed receipt');
writeJson($path, ['profiles' => str_repeat('b', 64)] + $record);
rcRefuse($verify, 'Different installed observations');
rcRefuse(fn() => rcSourceMap('windows-arm64'));
rcRefuse(fn() => rcRelease($work, 'macos-x64', $work));
echo "PASS: SDK inventory, CRC, IPA archiver, Studio template, native companions and installed receipts\n";
