<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

function windowsReleaseAssets(string $sdk, string $release): array
{
    $manifest = "$sdk/plugin-assets.json";
    ensure(
        !is_link($manifest) && is_dir($release) && !is_link($release),
        'Expected a Windows SDK and its unpacked release',
    );
    $pins = readJson($manifest);
    ensure($pins instanceof stdClass && count((array) $pins) === 22, 'Expected 22 Windows companions');
    $files = [];
    foreach ($pins as $name => $digest) {
        ensure(
            (bool) preg_match('~^windows/x64/surface_plugin_[a-z0-9_]+\.dll$~D', $name),
            'Invalid Windows companion name',
        );
        $path = "$release/" . str_replace('/', '-', $name);
        ensure(
            !is_link($path) && is_file($path) && hash_file('sha256', $path) === $digest,
            "Missing or changed library: $name",
        );
        $files[basename($name)] = [$path, $digest];
    }
    ensure(
        !array_diff(glob("$release/windows-x64-*.dll"), array_column($files, 0)),
        'Unexpected Windows release libraries',
    );
    return $files;
}
