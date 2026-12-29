<?php

declare(strict_types=1);

require __DIR__ . '/../tests/support.php';
require __DIR__ . '/../tests/process.php';
require __DIR__ . '/../scripts/package-catalog.php';

// Exercise the shipped package manager with both of its catalog inputs.
$root = workspace('managed-candidates');
$sdk = "$root/sdk";
$project = "$root/Example Ω";
directory($sdk);
directory($project);
foreach (['cli.php', 'plugins.php', 'local-plugins.php'] as $script) {
    ensure(copy(ROOT . "/scripts/$script", "$sdk/$script"), "Cannot stage $script");
}
if ($argc === 1) {
    buildCatalog(["$root/catalog", 'group' => 'mirrors', 'dev-client' => ROOT . '/tools/local-dev-client']);
    buildCatalog(["$root/extra", 'group' => 'embedded']);
} else {
    ensure($argc === 4 || $argc === 5, 'Supply the catalog root, producer digests and optional mobile output');
    foreach (['catalog' => $argv[2], 'extra' => $argv[3]] as $dir => $digest) {
        $source = "$argv[1]/$dir";
        ensure(!is_link($source) && preg_match('/^[0-9a-f]{64}$/D', $digest)
            && hash_file('sha256', "$source/catalog.json") === $digest, "Wrong producer digest: $dir");
        foreach (filesIn($source) as $name => $file) {
            ensure($name === 'catalog.json' || preg_match('~^packages/[a-z0-9.-]+\.zip$~D', $name), "Unexpected file: $name");
            directory(dirname("$root/$dir/$name"));
            ensure(copy($file, "$root/$dir/$name"), "Cannot copy $name");
        }
        echo "Producer catalog $dir: $digest\n";
    }
}
$base = readJson("$root/catalog/catalog.json");
$extra = readJson("$root/extra/catalog.json");
$versions = readJson(ROOT . '/scripts/component-versions.json');
ensure($base->sdk === $versions->sdk && $extra->sdk === $versions->sdk, 'Wrong catalog SDK');
$public = array_diff_key((array) $versions->plugins, inTreePlugins()) + ['dev-client' => $versions->{'dev-client'}];
$additional = (array) readJson(__DIR__ . '/versions.json');
foreach (['catalog' => [$base, $public], 'extra' => [$extra, $additional]] as $dir => [$index, $pins]) {
    ensure(count((array) $index->packages) === count($pins)
        && count(iterator_to_array(filesIn("$root/$dir"))) === count($pins) + 1, "Wrong inventory: $dir");
    foreach ($pins as $key => $version) {
        $slug = basename($key);
        $entry = $index->packages->{"surfacephp/$slug"};
        $file = "$root/$dir/packages/$slug-$version.zip";
        ensure($entry->version === $version && hash_file('sha256', $file) === $entry->sha256, "Wrong producer ZIP: $slug");
        checkSourceZip($file);
    }
}
$candidates = array_keys((array) $extra->packages);
$packages = (array) $base->packages + (array) $extra->packages;
ensure(count($packages) === count((array) $base->packages) + count($candidates), 'Overlapping catalogs');
ksort($packages);
if ($argc === 1) {
    buildCatalog(["$root/release", 'dev-client' => ROOT . '/tools/local-dev-client']);
    ensure(count($packages) === 85 && (array) readJson("$root/release/catalog.json")->packages == $packages,
        'Unified catalog differs from split catalogs');
}
file_put_contents("$sdk/sdk-version", $base->sdk);
file_put_contents("$sdk/catalog.sha256", hash_file('sha256', "$root/catalog/catalog.json"));
writeJson("$project/composer.json", ['name' => 'fixture/application']);
file_put_contents("$project/app.php", "<?php\n");
$env = [
    'SURFACE_LOCAL_RELEASE' => $root,
    'SURFACE_PLUGIN_CATALOG' => "$root/extra",
    'SURFACE_PLUGIN_CATALOG_SHA256' => hash_file('sha256', "$root/extra/catalog.json"),
    'COMPOSER_DISABLE_NETWORK' => '1',
] + getenv();
$cli = static function (array $args, ?string $error = null) use ($sdk, $project, $env): string {
    [$code, $out, $err] = testProcess([PHP_BINARY, "$sdk/local-plugins.php", 'plugin', ...$args], 120,
        $project, $env, $error === null);
    if ($error !== null) {
        ensure($code !== 0 && str_contains($err, $error), "Expected $error, got $code: $err");
    }
    return $out;
};
$verify = static function (array $expected) use ($project, $base): void {
    $manifest = readJson("$project/composer.json");
    ensure($manifest->provide->{'surfacephp/surface'} === $base->sdk, 'Wrong SDK pin');
    $locked = array_column(readJson("$project/composer.lock")->packages, 'version', 'name');
    $installed = array_column(readJson("$project/vendor/composer/installed.json")->packages, 'version', 'name');
    $pins = [];
    foreach ($expected as $name => $pin) {
        $pins[$name] = $pin->version;
        $zip = "$project/.surface/local/packages/" . basename($name) . "-$pin->version.zip";
        ensure(hash_file('sha256', $zip) === $pin->sha256, "Wrong staged archive: $name");
    }
    ensure($locked == $pins && $installed == $pins && (array) $manifest->require == $pins, 'Wrong managed package set');
};
$snapshot = static function () use ($project): array {
    $hashes = [];
    foreach (filesIn($project) as $name => $file) {
        $hashes[$name] = hash_file('sha256', $file);
    }
    ksort($hashes);
    return $hashes;
};
$list = '';
foreach ($packages as $name => $pin) {
    $list .= "$name $pin->version\n";
}
ensure(str_replace("\r\n", "\n", $cli(['list'])) === $list, 'CLI catalog differs');
$cli(['add', ...array_keys((array) $base->packages)]);
$verify((array) $base->packages);
$cli(['add', ...$candidates]);
$verify($packages);
echo output([PHP_BINARY, __DIR__ . '/exercise.php', $project]);
$manifest = file_get_contents("$project/composer.json");
$unsupported = json_decode($manifest, flags: JSON_THROW_ON_ERROR);
$unsupported->require->{'ext-pcntl'} = '*';
writeJson("$project/composer.json", $unsupported);
foreach (['android', 'ios'] as $platform) {
    $stage = "$root/$platform";
    $prepare = $platform === 'android'
        ? [ROOT . '/platform/android/prepare-app.php', ROOT, $stage, $project]
        : [ROOT . '/platform/apple/prepare-app.php', ROOT, $stage, $project, 'iPhoneSimulator', '17.0', '18.5'];
    foreach ([[ROOT . '/scripts/mobile.php', 'check', $project, '--platform', $platform], $prepare] as $command) {
        [$status, , $reason] = testProcess([PHP_BINARY, ...$command], 15, $root, ['SURFACE_DEV_CLIENT' => '0'] + $env, false);
        ensure($status !== 0 && !file_exists($stage) && str_contains($reason, "stock $platform native PHP runtime")
            && str_contains($reason, 'Project requires ext-pcntl')
            && !str_contains($reason, 'ext-zip') && !str_contains($reason, 'ext-openssl'), "Wrong mobile diagnostics: $reason");
    }
}
file_put_contents("$project/composer.json", $manifest);
$before = $snapshot();
ensure(str_contains($cli(['update', '--dry-run']), 'Verified local artifacts for ' . count($packages) . ' packages.'), 'Dry run failed');
ensure($snapshot() === $before, 'Dry run changed the project');
$path = "$root/extra/packages/websocket-" . $extra->packages->{'surfacephp/websocket'}->version . '.zip';
$original = file_get_contents($path);
file_put_contents($path, 'tampered', FILE_APPEND);
$cli(['sync'], 'SHA-256 mismatch: ' . basename($path));
ensure($snapshot() === $before, 'Failed sync changed the project');
file_put_contents($path, $original);
$cli(['sync']);
$verify($packages);
$cli(['remove', ...$candidates]);
$verify((array) $base->packages);
foreach ($candidates as $name) {
    ensure(!file_exists("$project/vendor/$name"), "Leftover package: $name");
}
echo 'Managed CLI: ', count($packages), " packages, dry run, corrupt ZIP rejection, retry and removal passed\n";

if (isset($argv[4])) {
    $dest = $argv[4];
    ensure(!is_link($dest) && !file_exists($dest), 'Use a fresh mobile project');
    $mobile = (array) $extra->packages;
    $expected = [
        'app-info', 'audio-recorder', 'battery', 'cache', 'csv', 'geo', 'geocoding', 'image-cropper',
        'in-app-review', 'path-provider', 'pdf', 'preferences', 'printing', 'qr-generator', 'sensors',
        'timezone', 'url-launcher', 'archive', 'websocket',
        ...array_keys(require __DIR__ . '/portable.php'),
    ];
    sort($expected, SORT_STRING);
    ensure(count($mobile) === 50 && array_map('basename', array_keys($mobile)) === $expected, 'Review the mobile package set');
    $cli(['remove', ...array_keys((array) $base->packages)]);
    $cli(['add', ...array_keys($mobile)]);
    $verify($mobile);
    copyTree($project, $dest);
    copy(__DIR__ . '/mobile/app.php', "$dest/app.php");
    ensure(copy(__DIR__ . '/mobile/extensions.php', "$dest/extensions.php"), 'Cannot copy mobile extension checks');
    foreach (['portable.php', 'exercise.php'] as $check) {
        ensure(copy(__DIR__ . "/$check", "$dest/$check"), "Cannot copy $check");
    }
    echo 'Mobile project: ', count($mobile), " managed packages from the producer ZIPs\n";
}
