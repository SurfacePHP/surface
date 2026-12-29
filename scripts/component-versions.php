<?php

declare(strict_types=1);

require __DIR__ . '/build.php';

function checkNsh(): void
{
    $repo = 'https://github.com/longbridge/nsh';
    foreach (['nsh-backend', '.'] as $dir) {
        $root = realpath(ROOT . "/$dir");
        $metadata = json_decode(output(['cargo', 'metadata', '--offline', '--no-deps', '--format-version', '1'], $root),
            flags: JSON_THROW_ON_ERROR);
        $deps = [];
        foreach ($metadata->packages as $package) {
            if (realpath($package->manifest_path) === "$root/Cargo.toml") {
                $deps = $package->dependencies;
            }
        }
        ensure($deps !== [], "Missing Cargo metadata: $dir");
        if ($dir === 'nsh-backend') {
            foreach ($deps as $dep) {
                if ($dep->name === 'nsh-core' && $dep->kind === null) {
                    $rev = substr($dep->source, -40);
                }
                if ($dep->name === 'nsh-engine' && $dep->kind === 'dev') {
                    $version = ltrim($dep->req, '^=');
                }
            }
            ensure(preg_match('/^[a-f0-9]{40}$/D', $rev) && preg_match('/^\d+\.\d+\.\d+$/D', $version), 'Invalid NSH pin');
            $source = "git+$repo?rev=$rev";
        }
        foreach ($deps as $dep) {
            if (str_starts_with($dep->name, 'nsh-')) {
                ensure($dep->source === $source && in_array($dep->req, ['*', "^$version", "=$version"], true),
                    "NSH revision mismatch: $dep->name in $dir");
            }
        }
        $core = false;
        foreach (explode('[[package]]', file_get_contents("$root/Cargo.lock")) as $item) {
            if (preg_match('/^name = "(nsh-[^"]+)"/m', $item, $match)) {
                ensure(str_contains($item, "version = \"$version\"") && str_contains($item, "source = \"$source#$rev\""),
                    "Stale NSH lock: $match[1] in $dir");
                $core = $core || $match[1] === 'nsh-core';
            }
        }
        ensure($core, "Missing NSH core in $dir");
    }
    foreach ([
        'scripts/prepare-nsh.php' => "/^const REVISION = '([a-f0-9]+)';\r?$/m",
        'platform/android/build-library-tool.sh' => '/rev-parse HEAD\)" == ([a-f0-9]+) /',
        'platform/android/build-apk.sh' => '/^nsh_rev=([a-f0-9]+)\r?$/m',
        'scripts/build-android-sdk.sh' => '/^nsh_rev=([a-f0-9]+)\r?$/m',
    ] as $name => $pattern) {
        preg_match_all($pattern, file_get_contents(ROOT . "/$name"), $matches);
        ensure($matches[1] === [$rev], "NSH revision mismatch in $name");
    }
    echo "NSH $version at $rev\n";
}

function pinCargo(array &$changes, string $dir, string $version, array $parents = []): void
{
    $manifest = "$dir/Cargo.toml";
    ensure((bool) preg_match('/^\[package\]\s+name\s*=\s*"(surface(?:[-_][\w-]+)?)"\s+version\s*=\s*"([^"]+)"/m',
        file_get_contents($manifest), $match), "Unexpected package header in $manifest");
    [, $name, $old] = $match;
    foreach ([$manifest, "$dir/Cargo.lock", ...$parents] as $file) {
        $text = $changes[$file] ?? file_get_contents($file);
        $pattern = '/^(name\s*=\s*"' . $name . '"\r?\nversion\s*=\s*")' . preg_quote($old, '/') . '"/m';
        $updated = preg_replace($pattern, '${1}' . $version . '"', $text, count: $count);
        ensure($count === 1, "Unmatched $name in $file; check lock files");
        if ($updated !== $text) {
            $changes[$file] = $updated;
        }
    }
}

$args = options(['additional'], ['write']);
$pins = readJson(__DIR__ . '/component-versions.json');
$plugins = $pins->plugins;
unset($pins->plugins);
$packages = [];
foreach ($plugins as $name => $version) {
    ensure((bool) preg_match('/^[a-z][a-z0-9-]+$/D', $name), 'Invalid plugin name');
    $packages[ROOT . '/' . publicPluginPath($name)] = $version;
}
ensure(!array_diff_assoc(inTreePlugins(), (array) $plugins), 'In-tree plugin versions differ');
if (isset($args['additional'])) {
    foreach (readJson($args['additional']) as $path => $version) {
        ensure(!isset($plugins->{basename($path)}), 'Duplicate component');
        $packages[$path] = $version;
    }
}
foreach ([...array_values((array) $pins), ...array_values($packages)] as $v) {
    ensure((bool) preg_match('/^(?:0|[1-9]\d*)(?:\.(?:0|[1-9]\d*)){2}(?:-(?:beta|rc)\.[1-9]\d*)?$/D', $v),
        "Invalid component version: $v");
}
checkNsh();
$changes = [];
pinCargo($changes, ROOT, $pins->sdk);
pinCargo($changes, ROOT . '/nsh-backend', $pins->sdk, [ROOT . '/Cargo.lock']);
pinCargo($changes, ROOT . '/platform/android/libraries', $pins->sdk);
foreach ($packages as $dir => $version) {
    $manifest = readJson("$dir/composer.json");
    ensure($manifest->name === 'surfacephp/' . basename($dir) && !property_exists($manifest, 'version'), "Invalid VCS package: $dir");
    foreach (["$dir/Cargo.toml", ...glob("$dir/native/*/Cargo.toml")] as $path) {
        if (is_file($path)) {
            pinCargo($changes, dirname($path), $version);
        }
    }
}
$file = ROOT . '/apps/surface-go/composer.json';
$go = readJson($file);
$catalog = $go->repositories[0]->options->versions;
$stock = [];
foreach (stockGoPackages((array) $plugins) as $name => $version) {
    $stock["surfacephp/$name"] = $version;
}
ensure(count((array) $catalog) === count($stock) && !array_diff_key($stock, (array) $catalog)
    && count((array) $go->require) === count($stock) + 1 && !array_diff_key($stock + ['php' => ''], (array) $go->require),
    'Surface Go plugin set differs from stock catalog');
$go->provide->{'surfacephp/surface'} = $pins->sdk;
$go->require->php = '^8.4.1';
foreach ($stock as $name => $pin) {
    $catalog->$name = $go->require->$name = $pin;
}
$text = json_encode($go, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if ($text !== str_replace("\r\n", "\n", file_get_contents($file))) {
    $changes[$file] = $text;
}
foreach ($changes as $path => $contents) {
    echo "$path\n";
    if (isset($args['write'])) {
        ensure(!is_link($path), "Linked destination: $path");
        file_put_contents($path, $contents);
    }
}
ensure(!$changes || isset($args['write']), 'Stale versions. Use --write and refresh Go composer.lock');
echo count($packages), ' plugins; ', count($changes), " updated files; SDK $pins->sdk\n";
