<?php

declare(strict_types=1);

require_once __DIR__ . '/cli.php';

function androidVersionCode(string $version): int
{
    ensure((bool) preg_match('/^(0|[1-9]\d{0,2})\.(0|[1-9]\d?)\.(0|[1-9]\d?)(?:-(beta|rc)\.([1-9]\d?))?$/D', $version, $parts),
        "Unsupported Android version: $version");
    $slot = match ($parts[4] ?? '') {
        'beta' => (int) $parts[5],
        'rc' => 100 + (int) $parts[5],
        default => 200,
    };
    return ($parts[1] * 10000 + $parts[2] * 100 + $parts[3]) * 200 + $slot;
}

if (realpath($argv[0]) === __FILE__) {
    $version = readJson(__DIR__ . '/component-versions.json')->sdk;
    $code = androidVersionCode($version);
    echo "SURFACE_ANDROID_VERSION_NAME=$version\nSURFACE_ANDROID_VERSION_CODE=$code\n";
}
