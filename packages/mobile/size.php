<?php

declare(strict_types=1);

require __DIR__ . '/../../scripts/cli.php';

function mobileBytes(string $file, bool $legacy): array
{
    $apk = new ZipArchive();
    ensure($apk->open($file, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, "Invalid APK: $file");
    $sizes = ['dual-ABI APK' => filesize($file)];
    foreach (['arm64-v8a', 'x86_64'] as $abi) {
        $entry = $apk->statName("lib/$abi/libphp.so");
        ensure(($entry['size'] ?? 0) > 0, "Missing PHP: $abi");
        $sizes["$abi libphp.so"] = $entry['size'];
        $sizes["$abi libphp.so in APK"] = $entry['comp_size'];
    }
    $sizes['CA and new notices in APK'] = 0;
    foreach (['surface-app/cacert.crt', 'OPENSSL-LICENSE', 'LIBZIP-LICENSE', 'MOZILLA-CA-LICENSE'] as $name) {
        $entry = $apk->statName("assets/$name");
        ensure($legacy ? $entry === false : ($entry['comp_size'] ?? 0) > 0, "Unexpected asset inventory: $name");
        $sizes['CA and new notices in APK'] += $entry['comp_size'] ?? 0;
    }
    $apk->close();
    echo basename($file), ' SHA-256 ', hash_file('sha256', $file), "\n";
    return $sizes;
}

$current = mobileBytes($argv[1], false);
$baseline = isset($argv[2]) ? mobileBytes($argv[2], true) : [];
foreach ($current as $label => $size) {
    $diff = $baseline ? sprintf(' (RC.5: %d; delta: %+d bytes)', $baseline[$label], $size - $baseline[$label]) : '';
    echo "$label: $size bytes$diff\n";
}
