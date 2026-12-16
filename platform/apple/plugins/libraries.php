<?php

declare(strict_types=1);

require __DIR__ . '/../../../scripts/plugins.php';

// Emit data only, never shell or linker expressions supplied by packages.
$records = [];
foreach (installedPackages($argv[1]) as $package) {
    $meta = $package->extra->surfacephp ?? null;
    if (!isset($meta->plugin, $meta->ios)) {
        continue;
    }
    $ios = $meta->ios;
    ensure(is_object($ios), "Invalid iOS configuration for $meta->plugin");
    pluginSettings($meta->plugin, $ios->infoPlist ?? new stdClass());
    foreach (['libraries', 'frameworks', 'weakFrameworks'] as $kind) {
        $items = $ios->$kind ?? [];
        ensure(is_array($items) && array_is_list($items), "Invalid iOS $kind");
        foreach ($items as $name) {
            ensure(is_string($name) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_+]*$/D', $name), "Invalid iOS $kind entry");
            $records["$kind $name"] = "$kind $name";
        }
    }
    $frameworks = $ios->xcframeworks ?? new stdClass();
    ensure(is_object($frameworks), 'Expected an object of iOS XCFrameworks');
    foreach ($frameworks as $name => $archive) {
        $url = $archive->url ?? '';
        $digest = $archive->sha256 ?? '';
        ensure(preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)
            && is_string($url) && preg_match('~^https://[a-zA-Z0-9.-]+/[\w./%-]+\.zip$~D', $url)
            && is_string($digest) && preg_match('/^[0-9a-f]{64}$/D', $digest),
            "Invalid XCFramework: $name");
        $record = "xcframeworks $name $digest $url";
        ensure(!isset($records[$name]) || $records[$name] === $record, "Conflicting XCFramework: $name");
        $records[$name] = $record;
    }
}
foreach ($records as $line) {
    echo "$line\n";
}
