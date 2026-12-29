<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-ios.php';

// Read only the signed application archives. Never execute their contents.
const NOTICES = [
    'PHP-LICENSE' => 'b42e4df5e50e6ecda1047d503d6d91d71032d09ed1027ba1ef29eed26f890c5a',
    'OPENSSL-LICENSE' => '7d5450cb2d142651b8afa315b5f238efc805dad827d91ba367d8516bc9d49e7a',
    'LIBZIP-LICENSE' => '84a3444c82344fe8e6e13e5745a3e74dc13abd714d307aa0eb41ae26e51f9ae7',
    'MOZILLA-CA-LICENSE' => 'fab3dd6bdab226f1c08630b1dd917e11fcb4ec5e1e020e2c16f83a0a13863e85',
    'surface-app/cacert.crt' => 'e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12',
];

function measureCounter(string $path, bool $ios, bool $current): array
{
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) === true, 'Invalid counter archive');
    $assets = $ios ? 'SurfacePHP.app/' : 'assets/';
    $budget = new RcStream(1);
    $bytes = ['archive' => filesize($path), 'unpacked files' => 0, 'added trust roots and notices (compressed)' => 0];
    $hashes = [];
    foreach (rcZipMembers($zip) as $name => [$index, , $size, $directory]) {
        checkSourceName($name);
        ensure(!preg_match('~(?:^|/)(?:probe-ca\.txt|[^/]+\.(?:key|pem|p8|p12|pfx|keystore|jks|mobileprovision))$~iD', $name),
            'Unexpected test certificate or signing material');
        if (!$directory) {
            $bytes['unpacked files'] += $size;
            $hashes[$name] = rcZipDigest($zip, $index, $budget);
        }
    }
    foreach (NOTICES as $name => $hash) {
        $entry = $assets . $name;
        if (!$current && !($name === 'PHP-LICENSE' && !$ios)) {
            ensure(!isset($hashes[$entry]), "Unexpected baseline resource: $entry");
        } else {
            ensure(($hashes[$entry] ?? '') === $hash, "Missing or changed resource: $entry " . ($hashes[$entry] ?? 'missing'));
            if ($ios || $name !== 'PHP-LICENSE') {
                $bytes['added trust roots and notices (compressed)'] += $zip->statName($entry)['comp_size'];
            }
        }
    }
    $binaries = $ios ? ['SurfacePHP.app/surface'] : ['lib/arm64-v8a/libphp.so', 'lib/x86_64/libphp.so'];
    foreach ($binaries as $name) {
        $item = $zip->statName($name);
        ensure(($item['size'] ?? 0) > 0, "Missing executable: $name");
        $bytes[$name] = $item['size'];
        $bytes["$name (compressed)"] = $item['comp_size'];
    }
    if ($ios) {
        $uuid = rcIosUuid($zip->getFromName($binaries[0], 1048576));
        $info = rcIosInfo($zip->getFromName($assets . 'Info.plist'));
        ensure($info['CFBundleIdentifier'] === 'dev.surfacephp.counter'
            && $info['CFBundleSupportedPlatforms'] === ['iPhoneSimulator']
            && $hashes[$assets . RC_IOS_LAUNCHER] === hash_file('sha256', ROOT . '/templates/app.php'),
            'Expected the counter for the ARM64 iOS Simulator');
        echo 'iOS Simulator SDK ', $info['DTPlatformVersion'], ", UUID $uuid\n";
    } else {
        ensure($hashes['assets/surface-app/app/counter.php'] === hash_file('sha256', ROOT . '/examples/counter.php')
            && trim($zip->getFromName('assets/surface-runtime-features')) === 'full'
            && count(preg_grep('~^lib/~', array_keys($hashes))) === 4,
            'Expected the dual-ABI Android counter');
        foreach (['arm64-v8a' => 183, 'x86_64' => 62] as $abi => $machine) {
            foreach (['libphp.so', 'libnsh.so'] as $lib) {
                $name = "lib/$abi/$lib";
                $header = $zip->getFromName($name, 20);
                ensure(is_string($header) && strlen($header) === 20 && str_starts_with($header, "\x7fELF\x02\x01\x01")
                    && substr($header, 16) === pack('vv', 3, $machine), "Expected 64-bit shared library: $name");
                echo "$name SHA-256 $hashes[$name]\n";
            }
        }
    }
    $zip->close();
    echo basename($path), ' SHA-256 ', $budget->digest($path), "\n";
    return $bytes;
}

ensure($argc === 4 && in_array($argv[1], ['ios', 'android'], true), 'Use PLATFORM OLD NEW');
$old = measureCounter($argv[2], $argv[1] === 'ios', false);
$new = measureCounter($argv[3], $argv[1] === 'ios', true);
echo "Bytes: ", basename($argv[2]), ' → ', basename($argv[3]), "\n";
foreach ($old as $key => $before) {
    $delta = $new[$key] - $before;
    $percent = $before ? sprintf(', %+.2f%%', 100 * $delta / $before) : '';
    printf("%s: %d → %d (%+d bytes, %+.3f MiB%s)\n", $key, $before, $new[$key], $delta, $delta / 1048576, $percent);
}
