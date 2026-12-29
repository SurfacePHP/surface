<?php

declare(strict_types=1);

require __DIR__ . '/plugins.php';

if (($argv[1] ?? '') === 'check') {
    $args = array_slice($argv, 2);
    $index = array_search('--platform', $args, true);
    ensure($index !== false && isset($args[$index + 1]) && count($args) <= 3, 'Expected check [project] --platform android|ios');
    [, $mode] = array_splice($args, $index, 2);
    ensure(in_array($mode, ['android', 'ios'], true), 'Expected android or ios');
    $path = $args[0] ?? '.';
} else {
    [, $mode, $path] = $argv;
}
$project = realpath($path);
ensure($project && is_file("$project/app.php"), "Expected a project containing app.php: $path");
ensure(in_array($mode, ['android', 'ios', 'ios-link'], true), 'Expected android or ios');
$checking = $mode !== 'ios-link';
if ($checking) {
    if (is_file("$project/composer.json") && !is_file("$project/vendor/composer/installed.json")) {
        $requires = (array) (readJson("$project/composer.json")->require ?? []);
        ensure(!array_filter(array_keys($requires), fn($key) => str_contains($key, '/')),
            'Missing Composer packages. Run composer install in the project.');
    }
    echo "Checking $mode plugin configuration\n";
    checkMobileExtensions($project, $mode);
    echo 'Runtime: ' . (implode(', ', nativeFeatures($project)) ?: 'core') . "\n";
}
if ($mode === 'android') {
    $plugins = discover($project);
    foreach ($plugins as $id => $plugin) {
        echo "$id\n";
        foreach ($plugin['maven'] ?? [] as $coordinate) {
            echo "  Maven: $coordinate\n";
        }
        foreach ($plugin['libraries'] ?? [] as $library) {
            echo '  Local: ' . basename($library) . "\n";
        }
    }
    [$metadata, $maven] = androidSettings(array_filter($plugins));
    if ($maven) {
        echo "Requires Gradle 8.14.5 and JDK 17 or 21\n";
    }
    echo "Android plugin configuration OK\n";
    exit;
}

// Emit data only, never shell or linker expressions supplied by packages.
$records = $info = $seen = [];
foreach (installedPackages($project) as $package) {
    $meta = $package->extra->surfacephp ?? null;
    if (!isset($meta->plugin)) {
        continue;
    }
    $id = $meta->plugin;
    ensure(is_string($id) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $id) && !isset($seen[$id]),
        'Invalid or duplicate plugin ID');
    $seen[$id] = true;
    if ($checking) {
        echo "$id\n";
    }
    $ios = $meta->ios ?? new stdClass();
    ensure(is_object($ios), "Invalid iOS configuration for $meta->plugin");
    foreach (pluginSettings($id, $ios->infoPlist ?? new stdClass()) as $key => $value) {
        ensure(!preg_match('/^(CFBundle|NSAppTransportSecurity)/', $key), "Reserved Info.plist key: $key");
        ensure(!isset($info[$key]) || $info[$key] === $value, "Conflicting Info.plist key: $key");
        $info[$key] = $value;
    }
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
        if ($checking) {
            echo "  XCFramework: $name\n";
        }
    }
}
if ($checking) {
    echo "iOS plugin configuration OK\n";
    exit;
}
foreach ($records as $line) {
    echo "$line\n";
}
