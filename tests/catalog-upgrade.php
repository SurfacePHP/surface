<?php

declare(strict_types=1);

require_once __DIR__ . '/local-release.php';

function upgradeContext(string $cli, string $kit, ?string $extra, string $home): array
{
    $version = trim(file_get_contents(dirname($cli) . '/sdk-version'));
    $env = [
        'HOME' => $home,
        'TMPDIR' => $home,
        'LANG' => 'C.UTF-8',
        'PATH' => '/usr/bin:/bin',
        'COMPOSER_DISABLE_NETWORK' => '1',
        'SURFACE_LOCAL_RELEASE' => $kit,
    ];
    if ($extra !== null) {
        $env['SURFACE_PLUGIN_CATALOG'] = $extra;
        $env['SURFACE_PLUGIN_CATALOG_SHA256'] = hash_file('sha256', "$extra/catalog.json");
    }
    $packages = [];
    foreach (array_filter(["$kit/catalog", $extra]) as $dir) {
        $index = readJson("$dir/catalog.json");
        ensure($index->sdk === $version && $index->schema === 1, 'Mismatched catalog');
        ensure(!array_intersect_key($packages, (array) $index->packages), 'Overlapping catalogs');
        $packages += (array) $index->packages;
        echo "$version ", count((array) $index->packages), ' catalog ', hash_file('sha256', "$dir/catalog.json"), "\n";
    }
    ensure(isset($packages['surfacephp/dev-client']), 'Missing Dev Client');
    unset($packages['surfacephp/dev-client']);
    ksort($packages);
    $run = static function (array $args, ?string $cwd = null, ?string $fail = null, array $override = []) use (
        $cli,
        $home,
        $env,
    ): string {
        $cmd = ['argv' => [$cli, ...$args], 'cwd' => $cwd ?? $home];
        $text = captureAcceptance($cmd, $home, $override + $env, 180);
        ensure(
            $fail === null ? $cmd['exit'] === 0 : $cmd['exit'] > 0 && str_contains($text, $fail),
            'Expected ' . ($fail ?? 'success') . ': ' . substr($text, -750),
        );
        return $text;
    };
    return [$version, $packages, $run];
}

function verifyUpgrade(string $project, string $version, array $entries, RcStream $budget): void
{
    $pins = array_map(fn($entry) => $entry->version, $entries);
    localPins($project, $version, $pins);
    $expected = [];
    $files = 0;
    foreach ($entries as $name => $entry) {
        ensure(preg_match('~^surfacephp/([a-z0-9-]+)$~D', $name, $match) === 1, 'Unexpected package name');
        $archive = rcPath("packages/$match[1]-$entry->version.zip");
        $expected[$archive] = $entry->sha256;
        foreach ($entry->native as $key => $sha) {
            ensure(!isset($expected["native/$key"]), "Duplicate native library: $key");
            $expected[rcPath("native/$key")] = $sha;
        }
        $path = "$project/.surface/local/$archive";
        ensure($budget->digest($path) === $entry->sha256, "Changed source archive: $name");
        $zip = new ZipArchive();
        ensure($zip->open($path, ZipArchive::RDONLY) === true, "Invalid archive: $name");
        try {
            $contents = [];
            foreach (rcZipMembers($zip, true) as $rel => [$index]) {
                $contents[$rel] = rcZipDigest($zip, $index, $budget);
            }
            ksort($contents);
            ensure(localSnapshot("$project/vendor/$name") === $contents, "Incorrectly installed package: $name");
            $files += count($contents);
        } finally {
            $zip->close();
        }
    }
    $actual = localSnapshot("$project/.surface/local");
    ensure(isset($actual['state.json']), 'Missing install state');
    unset($actual['state.json']);
    ksort($expected);
    ensure($actual === $expected, 'Missing or stale package files or native libraries');
    echo
        "$version ",
        count($entries),
        " packages, $files matching files, ",
        count($expected) - count($entries),
        ' native assets, ',
        json_encode(array_count_values($pins), JSON_THROW_ON_ERROR),
        "\n";
}

function exerciseUpgrade(string $home, array $paths, array $args): void
{
    [$previousCli, $oldKit, $cli, $kit] = $paths;
    [$oldVersion, $old, $previous] = upgradeContext($previousCli, $oldKit, $args['old-extra'] ?? null, $home);
    [$version, $new, $current] = upgradeContext($cli, $kit, $args['extra'] ?? null, $home);
    $all = $new;
    $additions = array_diff_key($new, $old);
    $expected = [];
    $portable = require __DIR__ . '/../packages/portable.php';
    foreach (inTreePlugins() as $slug => $pin) {
        if ($oldVersion === '1.0.0-rc.4' && !isset($portable[$slug])) {
            continue;
        }
        $expected["surfacephp/$slug"] = $pin;
    }
    $size = isset($args['extra']) ? 100 : 84;
    ensure(
        count($new) === $size
        && !array_diff_key($old, $new)
        && ($oldVersion === '1.0.0-rc.4' ? count($additions) === 31 : !$additions || count($additions) === 50)
        && (!$additions || array_map(fn($entry) => $entry->version, $additions) === $expected),
        'Unexpected additions or missing plugins',
    );
    // Updating a project must never opt it in to a new plugin.
    $new = array_intersect_key($new, $old);
    $budget = new RcStream();
    $project = "$home/Upgrade Ω";
    $previous(['new', $project]);
    $previous(['plugin', 'add', ...array_keys($old)], $project);
    verifyUpgrade($project, $oldVersion, $old, $budget);
    file_put_contents("$project/.surface/keep.txt", 'User notes Ω');
    $saved = localSnapshot($project);
    $plan = $current(['plugin', 'update', '--dry-run'], $project);
    $lines = [];
    foreach ($new as $name => $entry) {
        $before = $old[$name]->version;
        if ($before !== $entry->version) {
            $lines[] = "$name: $before -> $entry->version";
        }
    }
    $changes = count($lines);
    if ($oldVersion !== $version) {
        $lines[] = "surfacephp/surface: $oldVersion -> $version";
    }
    $actual = array_filter(preg_split('/\R/', $plan), fn($line) => str_contains($line, ' -> '));
    sort($actual);
    sort($lines);
    ensure($lines && $lines === $actual, 'Wrong update plan');
    ensure(str_contains($plan, 'No changes made.') && localSnapshot($project) === $saved, 'Dry run changed files');
    if (isset($args['extra'])) {
        $extra = $args['extra'];
        $bad = "$home/Incomplete catalog";
        copyTree($extra, $bad);
        $artifacts = [glob("$bad/packages/*.zip")[0]];
        if (is_dir("$bad/native")) {
            $native = localSnapshot("$bad/native");
            ensure($native !== [], 'Empty native directory');
            $artifacts[] = "$bad/native/" . array_key_first($native);
        }
        foreach ($artifacts as $file) {
            ensure(!is_link($file) && realpath($file) === $file, 'Unexpected artifact link');
            file_put_contents($file, 'truncated-download-test', FILE_APPEND);
            foreach ([['--dry-run'], []] as $flags) {
                $current(['plugin', 'update', ...$flags], $project, 'SHA-256 mismatch: ' . basename($file), [
                    'SURFACE_PLUGIN_CATALOG' => $bad,
                ]);
                ensure(localSnapshot($project) === $saved, 'Failed update modified files');
            }
            copy($extra . substr($file, strlen($bad)), $file);
            echo 'Rejected damaged ', basename($file), " twice; project unchanged\n";
        }
    }
    $current(['plugin', 'update'], $project);
    verifyUpgrade($project, $version, $new, $budget);
    $after = localSnapshot($project);
    foreach (['app.php', '.gitignore', '.surface/keep.txt'] as $name) {
        ensure($after[$name] === $saved[$name], "Unrelated file changed: $name");
    }
    ensure(
        !str_contains($current(['plugin', 'update', '--dry-run'], $project), ' -> '),
        'Repeated plan includes changes',
    );
    ensure(localSnapshot($project) === $after, 'Second dry run changed files');
    $moved = "$home/Relocated project";
    mkdir($moved, 0700);
    foreach (['composer.json', 'composer.lock', 'app.php'] as $name) {
        copy("$project/$name", "$moved/$name");
    }
    $current(['plugin', 'sync'], $moved);
    verifyUpgrade($moved, $version, $new, $budget);
    if ($additions) {
        $current(['plugin', 'add', ...array_keys($additions)], $moved);
        verifyUpgrade($moved, $version, $all, $budget);
        $current(['plugin', 'remove', ...array_keys($additions)], $moved);
        verifyUpgrade($moved, $version, $new, $budget);
    }
    echo "PASS: $changes package upgrades, ", count($new) - $changes, " unchanged, dry run and offline restore\n";
}

umask(0077);
interruptAcceptance();
$paths = array_map('realpath', array_splice($argv, 1, 4));
$args = options(['old-extra', 'extra']);
ensure(
    count($paths) === 4
    && !in_array(false, $paths, true)
    && !isset($args[0])
    && isset($args['extra']) === isset($args['old-extra']),
    'Supply previous CLI, old kit, CLI, kit and optionally both extra catalogs',
);
foreach ($args as $key => $path) {
    ensure(is_dir($path), 'Missing extra catalog');
    $args[$key] = realpath($path);
}
$home = temporary(realpath(sys_get_temp_dir()), 'surface-catalog-upgrade-');
try {
    exerciseUpgrade($home, $paths, $args);
} finally {
    removeTree($home);
}
