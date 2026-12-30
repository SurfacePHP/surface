<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-evidence.php';

function rcMember(ZipArchive $zip, string $name): string
{
    $stream = $zip->getStream($name);
    ensure(is_resource($stream), "Missing ZIP member: $name");
    $hash = hash_init('sha256');
    try {
        ensure(hash_update_stream($hash, $stream) === $zip->statName($name)['size'], "Truncated member: $name");
        return hash_final($hash);
    } finally {
        fclose($stream);
    }
}

function rcInstalledInventory(string $kit, object $report, bool $stock = false): array
{
    $sdk = "$kit/surface-sdk-linux-x64.zip";
    $index = readJson("$kit/catalog/catalog.json");
    $packages = rcProfileCatalog($report, "$kit/catalog");
    $pins = readJson(__DIR__ . '/component-versions.json');
    $versions = (array) $pins->plugins + ['dev-client' => $pins->{'dev-client'}];
    $selection = $stock ? stockGoPackages($versions) : (array) $pins->plugins;
    ensure($index->schema === 1 && $report->schema === 1 && str_starts_with($report->host, 'Linux ')
        && $report->version === $pins->sdk && $index->sdk === $pins->sdk && str_starts_with($report->php, 'PHP 8.5.12 ')
        && $report->sdkSha256 === hash_file('sha256', $sdk) && $report->fixturesSha256 === null
        && count($report->catalogs) === 1 && rcExactMap($report->catalogs[0], ['sha256' => hash_file('sha256', "$kit/catalog/catalog.json"), 'entries' => count($versions)])
        && count($packages) === 85 && rcExactMap((object) array_map(fn($entry) => $entry->version, $packages), $versions)
        && count($selection) === ($stock ? 33 : 84)
        && $report->selection == (object) array_intersect_key($packages, $selection),
        'Unexpected public SDK, catalog, selection or host');
    foreach (['runner' => 'acceptance.php', 'processRunner' => 'acceptance-process.php', 'androidBuild' => 'android-libraries.php',
        'packageAbi' => 'package-abi.php', 'packageFixture' => 'runtime/package/app.php'] as $key => $name) {
        ensure($report->{$key . 'Sha256'} === hash_file('sha256', ROOT . "/tests/$name"), "Different acceptance input: $name");
    }
    $install = $report->tests->install;
    rcCheckedCommands($install);
    $commands = array_column($install->commands, 'argv');
    $cli = $commands[1][0];
    $root = dirname($cli);
    $release = $commands[0][3];
    ensure($install->plugins === 84 && $install->selected === count($selection) && $install->level === 'runtime'
        && str_starts_with($root, '/') && basename($root) === 'Установка SDK' && basename($cli) === 'surface'
        && $commands === [['sh', "$release/install.sh", '--from', $release], [$cli, '--version'], [$cli, '--help'],
            ["$root/php.bin", '-n', '-v'], [$cli, 'plugin', 'list']], 'Different installed CLI or missing checks');
    $zip = apkFile($sdk);
    ensure(trim($zip->getFromName('sdk-version')) === $pins->sdk
        && trim($zip->getFromName('catalog.sha256')) === $report->catalogs[0]->sha256
        && rcMember($zip, 'surface') === $install->cliSha256, 'Different installed archive');
    $assets = json_decode($zip->getFromName('plugin-assets.json'), true, flags: JSON_THROW_ON_ERROR);
    $zip->close();
    ensure(hash_file('sha256', "$kit/install.sh") === hash_file('sha256', ROOT . '/installer/install.sh'), 'Wrong installer');
    return [$sdk, $packages, $assets];
}

function rcVerifyResults(object $report, array $names): void
{
    ensure(count((array) $report->tests) === count($names) && !array_diff($names, array_keys((array) $report->tests))
        && rcExactMap($report->counts, ['PASS' => count($names)]), 'Missing, failed or extra cases');
    foreach ($report->tests as $name => $row) {
        rcCheckedCommands($row);
        if ($name === 'install' || str_starts_with($name, 'profile/')) {
            ensure(!array_any($row->commands, fn($cmd) => property_exists($cmd, 'expectedError')), "Unexpected negative command in $name");
        }
    }
}

function rcProjectCommands(object $tests, string $group, array $selected, array $libs, bool $apkBuild = false): void
{
    rcProjectCommandSet($tests, $group, $selected, $libs, $apkBuild, null);
}

// The Linux kit places its scripts under checks/. Its Device and retained
// selection runs request Linux only. Full SDK profiles check both mobile targets.
function rcProjectCommandSet(object $tests, string $group, array $selected, array $libs, bool $apkBuild, ?string $kit): void
{
    $cli = $tests->install->commands[1]->argv[0];
    $sdk = dirname($cli);
    $work = dirname($sdk);
    $project = $tests->{"composer/$group"}->commands[0]->argv[2];
    ensure(dirname($project, 2) === $work && basename($project) === 'Проект Ω' && str_starts_with(basename(dirname($project)), 'case-'),
        'Unexpected project location');
    $bundle = dirname($project) . '/Standalone bundle';
    $php = ["$sdk/php.bin", '-n'];
    $plugins = [...$php, "$sdk/plugins.php"];
    $features = [...$plugins, 'features', $project];
    $expected = [
        'composer' => [[$cli, 'new', $project], ...($selected ? [[$cli, 'plugin', 'add', ...$selected]] : []), $features],
        'linux' => [[$cli, 'check', $project], [$cli, 'build', $project, $bundle], ["$bundle/surface", '--check']],
    ];
    if ($selected) {
        $expected['remove'] = [[$cli, 'plugin', 'remove', ...$selected], $features, [...$plugins, 'discover', $project]];
    }
    $admob = in_array('admob', $selected, true);
    if ($kit !== null) {
        ensure(!$apkBuild && $selected === match ($group) {
            'empty' => [], 'device' => ['device'], 'files' => ['files'], 'clipboard' => ['clipboard'],
            'combined' => ['clipboard', 'files'],
        } && $tests->install->commands[0]->argv === ['sh', "$kit/install.sh", '--from', $kit], 'Wrong Linux kit project');
    }
    foreach ($kit === null ? ['android', 'ios'] : [] as $target) {
        $check = [$cli, 'check', $project, '--platform', $target];
        $case = $tests->{"$target/$group"};
        $build = $apkBuild && $target === 'android';
        ensure(!property_exists($case, 'unavailable') && $case->level === ($build ? 'build' : 'analysis'),
            "Unexpected mobile restriction: $target/$group");
        $config = $target === 'android' ? [...$plugins, 'discover', $project] : [...$php, "$sdk/mobile.php", 'ios-link', $project];
        $expected[$target] = [...($admob ? [$check] : []), $check, $config];
        if ($build) {
            $apk = dirname($project) . "/$group.apk";
            $tools = dirname($case->commands[count($expected[$target]) + 1]->argv[0] ?? '');
            ensure(str_starts_with($tools, '/') && str_ends_with($tools, '/build-tools/36.0.0')
                && rcPath(substr($tools, 1)) === substr($tools, 1), 'Different Android build tools');
            array_push($expected[$target], [$cli, 'build', $project, $apk, '--platform', 'android'],
                ["$tools/apksigner", 'verify', $apk], ["$tools/aapt", 'dump', 'badging', $apk],
                ["$tools/aapt", 'dump', 'permissions', $apk], ["$tools/aapt", 'dump', 'xmltree', $apk, 'AndroidManifest.xml']);
        }
    }
    foreach ($expected as $target => $wanted) {
        $calls = $tests->{"$target/$group"}->commands;
        $negative = $admob && in_array($target, ['android', 'ios'], true);
        foreach ($calls as $i => $call) {
            $reason = $negative && $i === 0 ? 'Missing or invalid SURFACE_ADMOB_APP_ID' : null;
            ensure(($call->expectedError ?? null) === $reason, "Unexpected failure in $target/$group");
            $cwd = array_slice($call->argv, 0, 2) === [$cli, 'plugin'] ? $project : $work;
            ensure($call->cwd === $cwd, "Different SDK or project in $target/$group");
        }
        if ($target === 'linux') {
            $probes = array_splice($calls, count($wanted));
            ensure(count($probes) === count($libs), 'Wrong number of ABI probes');
            $seen = [];
            foreach ($probes as $probe) {
                $args = $probe->argv;
                [$script, $lib, $plugin] = array_splice($args, -3);
                $name = "libsurface_plugin_$plugin.so";
                ensure(rcPhpBinary(array_shift($args)) && in_array($args, [
                    ['-d', 'ffi.enable=1'], ['-d', 'extension=ffi.so', '-d', 'ffi.enable=1'],
                ], true) && ($kit === null ? str_ends_with($script, '/tests/package-abi.php') : $script === "$kit/checks/package-abi.php")
                    && $lib === "$bundle/lib/plugins/$name"
                    && isset($libs["linux/$name"]) && !isset($seen[$name]), 'Unexpected ABI probe');
                $seen[$name] = true;
            }
        }
        ensure(array_column($calls, 'argv') === $wanted, "Different SDK or project in $target/$group");
    }
}

function rcStockApk(object $row, array $metadata, string $version, string $runtime): void
{
    $permissions = ['android.permission.INTERNET'];
    foreach ($metadata as $spec) {
        array_push($permissions, ...($spec->android->permissions ?? []));
    }
    foreach (['push' => 'POST_NOTIFICATIONS', 'speech' => 'RECORD_AUDIO'] as $name => $permission) {
        if (isset($metadata[$name])) {
            $permissions[] = "android.permission.$permission";
        }
    }
    $permissions = array_unique($permissions);
    sort($permissions);
    ensure($row->level === 'build' && $row->versionName === $version && $row->versionCode === androidVersionCode($version)
        && $row->compressedRuntimeSha256 === $runtime && rcHash($row->apkSha256)
        && is_int($row->bytes) && $row->bytes > 0 && is_int($row->dexCount) && $row->dexCount > 0
        && $row->services === (int) isset($metadata['background-tasks']) && $row->permissions === $permissions
        && $row->mergedPermissions === [] && rcExactMap($row->extraJni, ['arm64-v8a' => [], 'x86_64' => []]),
        'Unexpected APK, merged permissions, services or JNI libraries');
}

// The full source matrix checks every mobile configuration. The separate Go
// matrix actually builds and verifies each APK, including empty and combined.
function rcPublicProjects(string $kit, object $report, bool $apkBuild = false): array
{
    [$sdk, $packages, $assets] = rcInstalledInventory($kit, $report, $apkBuild);
    $runtime = $apks = [];
    if ($apkBuild) {
        $zip = apkFile($sdk);
        $runtime = rcAndroidRuntime($zip);
        $zip->close();
        $fingerprint = androidRuntimeDigest($runtime);
    }
    $public = array_keys((array) $report->selection);
    sort($public);
    $groups = ['empty' => []];
    foreach ($public as $name) {
        $groups[$name] = [$name];
    }
    $groups['combined'] = $public;
    ensure(rcExactMap($report->projects, $groups) && $report->targets === ['linux', 'android', 'ios']
        && $report->assetHashes == new stdClass() && is_object($report->androidRuntime)
        && array_map(static fn(object $lib) => (array) $lib, (array) $report->androidRuntime) === $runtime,
        'Different project matrix');
    $tests = $report->tests;
    $expected = ['install'];
    $ios = [];
    foreach ($groups as $group => $selected) {
        foreach (['composer', 'linux', 'android', 'ios', 'remove'] as $target) {
            if (!$selected && $target === 'remove') {
                continue;
            }
            $key = "$target/$group";
            $level = match ($target) {
                'android' => $apkBuild ? 'build' : 'analysis',
                'ios' => 'analysis',
                default => 'runtime',
            };
            ensure($tests->$key->level === $level, "Wrong observation level: $key");
            $expected[] = $key;
        }
        [$meta, $count] = rcPackageInventory("$kit/catalog", $packages, $selected);
        rcInstallation($tests->{"composer/$group"}, $meta, $count);
        $libs = $registry = $native = $sources = [];
        foreach ($meta as $slug => $spec) {
            if (!isset($spec->plugin)) {
                continue;
            }
            $plugin = $spec->plugin;
            if (in_array('linux', $spec->desktopPlatforms ?? ['linux'], true)) {
                $file = "linux/libsurface_plugin_$plugin.so";
                $libs[$file] = $assets[$file];
            }
            if (isset($spec->android)) {
                $registry[$plugin] = $spec->android->class;
            } else {
                $native[] = $plugin;
            }
            if (!isset($ios[$slug])) {
                $file = 'native/apple-mobile/Plugin.m';
                $zip = apkFile("$kit/catalog/packages/$slug-{$packages[$slug]->version}.zip");
                $ios[$slug] = rcMember($zip, $file);
                $zip->close();
                ensure($ios[$slug] === hash_file('sha256', ROOT . '/' . publicPluginPath($slug) . "/$file"), "Stale iOS source: $slug");
            }
            $sources[$slug] = $ios[$slug];
        }
        sort($native);
        $android = $tests->{"android/$group"};
        ensure(rcExactMap($tests->{"linux/$group"}->libraries, $libs), "Different Linux libraries: $group");
        ensure(rcExactMap($android->registry, $registry)
            && $android->native === $native && $android->id === 'dev.surfacephp.test.p' . str_replace('-', '', $group)
            && rcExactMap($tests->{"ios/$group"}->sources, $sources), "Different platform inputs: $group");
        rcProjectCommands($tests, $group, $selected, $libs, $apkBuild);
        if ($apkBuild) {
            rcStockApk($android, $meta, $report->version, $fingerprint);
            ensure(!in_array($android->apkSha256, $apks, true), 'Reused a project APK');
            $apks[$group] = $android->apkSha256;
        }
    }
    rcVerifyResults($report, $expected);
    return ['projects' => count($groups), 'cases' => count($expected), 'standalone' => count($groups),
        'iosSources' => count($ios), 'mobileConfigurations' => 2 * count($groups)]
        + ($apkBuild ? ['apks' => $apks, 'runtime' => $fingerprint] : []);
}

function rcIdle(object $result, string $sdk): object
{
    $zip = apkFile($sdk);
    $app = $zip->getFromName('sdk/src/App.php');
    $probe = preg_replace('/public static function tick\(\): \?string\s*\{/',
        '$0' . "\n        file_put_contents(getenv('TICK_TRACE'), hrtime(true) . PHP_EOL, FILE_APPEND);", $app, count: $count);
    ensure($count === 1 && hash('sha256', $app) === $result->appClass && $result->appClass === hash_file('sha256', ROOT . '/src/App.php')
        && hash('sha256', $probe) === $result->instrumented && $result->runtime === rcMember($zip, 'surface-core.bin'),
        'Different idle probe, application class or runtime');
    $zip->close();
    ensure($result->idleWindows === 5 && $result->chains === 2 && is_int($result->ticks) && $result->ticks >= 12
        && rcExactMap($result->renderer, ['renderer' => 'cairo', 'disabled' => 'gl,vulkan', 'software' => false, 'sapi' => 'embed']),
        'Missing idle, wakeup or renderer checks');
    return $result;
}

function rcStudio(string $app, string $sdk, array $assets, array $packages): string
{
    $zip = apkFile($app);
    $source = apkFile($sdk);
    $plugins = [];
    $executable = false;
    foreach (rcZipMembers($zip) as $name => [, $mode, , $dir]) {
        $parts = explode('/', $name);
        ensure($parts[0] === 'Application' && !array_intersect($parts, ['.env.local', '.surface', '.git']), 'Unexpected Studio output');
        if ($name === 'Application/surface') {
            $executable = !$dir && ($mode & 0111) !== 0;
        }
        if (str_starts_with($name, 'Application/lib/plugins/')) {
            $plugins[] = $name;
        }
    }
    $rows = json_decode($zip->getFromName('Application/app/vendor/composer/installed.json'), flags: JSON_THROW_ON_ERROR)->packages;
    ensure(count($rows) === 1 && $rows[0]->name === 'surfacephp/device' && $rows[0]->version === $packages['device']->version,
        'Different Studio installation');
    $device = 'Application/lib/plugins/libsurface_plugin_device.so';
    $composer = json_decode($zip->getFromName('Application/app/composer.json'), flags: JSON_THROW_ON_ERROR);
    ensure($plugins === [$device] && rcMember($zip, $device) === $assets['linux/libsurface_plugin_device.so'] && $executable
        && $composer->provide->{'surfacephp/surface'} === trim($source->getFromName('sdk-version'))
        && str_contains($zip->getFromName('Application/app/app.php'), 'Updated '), 'Unexpected Studio demo runtime or missing edit');
    foreach (['surface' => 'app-launcher.sh', 'surface.bin' => 'surface-core.bin',
        'lib/libphp.so' => 'lib/libphp.so', 'sdk/src/App.php' => 'sdk/src/App.php'] as $target => $original) {
        ensure(rcMember($zip, "Application/$target") === rcMember($source, $original), "Different Studio binary: $target");
    }
    $zip->close();
    $source->close();
    return hash_file('sha256', $app);
}

function rcStudioDeb(string $folder): object
{
    $report = readJson("$folder/observations.json");
    $zip = apkFile("$folder/application.zip");
    foreach (['surface', 'surface.bin', 'app/app.php', 'lib/plugins/libsurface_plugin_device.so'] as $name) {
        $files[$name] = rcMember($zip, "Application/$name");
    }
    $zip->close();
    ensure(rcHash($report->deb) && rcExactMap($report->files, $files) && rcExactMap($report, [
        'package' => 'dev.surfacephp.app', 'version' => '1.0.0', 'deb' => $report->deb, 'files' => $report->files,
        'driver' => hash_file('sha256', ROOT . '/tests/studio-browser.mjs'), 'test' => hash_file('sha256', ROOT . '/tests/studio-browser.php'),
    ]), 'Different Studio DEB or browser test');
    return $report;
}

function rcAndroidRuntime(ZipArchive $sdk): array
{
    $info = json_decode($sdk->getFromName('android/runtime.json'), flags: JSON_THROW_ON_ERROR);
    $file = tmpfile();
    $path = stream_get_meta_data($file)['uri'];
    $stream = $sdk->getStream('android/runtime.zip');
    try {
        ensure(stream_copy_to_stream($stream, $file) === $sdk->statName('android/runtime.zip')['size']
            && fflush($file) && hash_file('sha256', $path) === $info->sha256 && count((array) $info->libraries) === 4,
            'Invalid packaged Android template');
        $zip = apkFile($path);
        ensure(count(apkEntries($zip)) === 4, 'Unexpected runtime library set');
        foreach (RUNTIME_LIBS as $name) {
            ensure(rcMember($zip, $name) === $info->libraries->$name, "Changed packaged library: $name");
            $libs[$name] = compressedMember($zip, $name);
        }
        $zip->close();
        return $libs;
    } finally {
        fclose($stream);
        fclose($file);
    }
}

function rcLaunchers(string $folder, string $kit, string $sdk, array $packages, array $assets): object
{
    $projects = [
        'go' => ['go', array_keys(stockGoPackages($packages))],
        'dev' => ['client', ['device', 'force-update', 'qr-scanner']],
        'custom' => ['custom', ['device', 'force-update', 'qr-scanner', 'dev-client']],
        'device' => ['device', ['device']],
    ];
    $builds = readJson("$folder/results.json");
    $pins = readJson(__DIR__ . '/component-versions.json');
    ensure(count((array) $builds) === 4 && !array_diff_key($projects, (array) $builds), 'Different Android build set');
    $zip = apkFile($sdk);
    $libraries = rcAndroidRuntime($zip);
    foreach (RC_MOBILE_RESOURCES as $resource => $hash) {
        ensure(rcMember($zip, "android/assets/$resource") === $hash, "Wrong SDK resource: $resource");
    }
    $builtin = rcMember($zip, 'sdk/src/DevClient.php');
    $zip->close();
    $custom = rcMember(apkFile("$kit/catalog/packages/dev-client-{$pins->{'dev-client'}}.zip"), 'src/DevClient.php');
    foreach ($projects as $name => [$suffix, $selected]) {
        $build = $builds->$name;
        $path = "$folder/$name.apk";
        $version = match ($name) {
            'go' => $pins->go, 'custom' => $pins->{'dev-client'}, default => $pins->sdk,
        };
        [$specs] = rcPackageInventory("$kit/catalog", $packages, $selected);
        $registry = $expected = [];
        foreach ($specs as $slug => $spec) {
            $expected["surfacephp/$slug"] = $packages[$slug]->version;
            if (isset($spec->android)) {
                $registry[$spec->plugin] = $spec->android->class;
            }
        }
        $apk = apkFile($path);
        ensure($build->status === 'PASS' && $build->id === "dev.surfacephp.$suffix" && $build->versionName === $version
            && $build->versionCode === androidVersionCode($version) && rcExactMap($build->packages, $expected)
            && $build->native === ['device'] && rcExactMap($build->registry, $registry)
            && hash_file('sha256', $path) === $build->apkSha256 && $build->compressedRuntimeSha256 === verifyRuntime($apk, $libraries),
            "Wrong launcher, package pins or runtime: $name");
        $names = array_keys(apkEntries($apk));
        foreach (RC_MOBILE_RESOURCES as $resource => $hash) {
            ensure(rcMember($apk, "assets/$resource") === $hash, "Wrong $name resource: $resource");
        }
        ensure(!array_any($names, fn($entry) => basename($entry) === 'probe-ca.txt'), "Test CA in $name APK");
        ensure(rcExactMap(json_decode($apk->getFromName('assets/surface-plugins.json'), flags: JSON_THROW_ON_ERROR), $registry)
            && $build->dexCount === verifyDex($apk, array_values($registry), isset($registry['qr_scanner'])), 'Wrong APK registry or DEX');
        $libs = preg_grep('~^lib/.*[^/]$~D', $names);
        ensure(count($libs) === 6, 'Wrong Android library count');
        foreach (['arm64-v8a', 'x86_64'] as $abi) {
            $lib = "$abi/libsurface_plugin_device.so";
            ensure(rcMember($apk, "lib/$lib") === $assets["android/$lib"], 'Wrong Android Device binary');
        }
        $app = 'assets/surface-app/';
        $project = $app . 'app/project/';
        if ($name === 'dev' || $name === 'custom') {
            ensure(!array_any($names, fn($key) => str_starts_with($key, $project)) && in_array($app . 'app/dev.php', $names, true)
                && rcMember($apk, $app . 'src/DevClient.php') === ($name === 'custom' ? $custom : $builtin), 'Wrong Dev Client contents');
        } else {
            $source = ROOT . ($name === 'go' ? '/apps/surface-go' : '/examples/device');
            foreach ($name === 'go' ? ['app.php', 'Servers.php'] : ['app.php'] as $file) {
                ensure(rcMember($apk, $project . $file) === hash_file('sha256', "$source/$file"), "Different launcher PHP: $name");
            }
        }
        $apk->close();
    }
    return $builds;
}

function rcInstalledCase(object $case, object $build): void
{
    ensure($case->status === 'PASS' && $case->exit === 0 && $case->versionPinned === true
        && (!property_exists($case, 'crash') || $case->crash === false) && (is_float($case->seconds) || is_int($case->seconds))
        && $case->seconds > 0 && rcHash($case->logSha256)
        && array_all(['apkSha256', 'versionName', 'versionCode'], fn($key) => $case->$key === $build->$key),
        'Device did not run the verified APK');
}

function rcEmulator(string $folder, string $apps, object $builds, string $sdk, bool $live = false): array
{
    $device = readJson("$folder/device/results.json");
    $report = readJson("$folder/pairing/results.json");
    $zip = apkFile($sdk);
    ensure($report->sdk === trim($zip->getFromName('sdk-version')) && $report->sdkSha256 === rcMember($zip, 'surface')
        && $report->serverSha256 === rcMember($zip, 'preview-server.php'), 'Different preview SDK');
    $zip->close();
    ensure($device->device === $report->device && str_contains($report->device, 'x86_64')
        && $device->host === $report->host && str_starts_with($report->host, 'Linux ')
        && array_keys((array) $device->cases) === ['device'] && $device->providerSha256 === null
        && $report->manifestSha256 === hash_file('sha256', "$apps/results.json")
        && $report->testSha256 === hash_file('sha256', ROOT . '/tests/android-pairing.php')
        && $report->projectSha256 === hash_file('sha256', ROOT . '/tests/runtime/pairing/app.php'), 'Different emulator or test');
    $single = $device->cases->device;
    rcInstalledCase($single, $builds->device);
    $cmd = $single->command;
    ensure($single->testSha256 === hash_file('sha256', ROOT . '/tests/android-device.php')
        && rcPhpBinary($cmd[0]) && str_ends_with($cmd[1], '/tests/android-device.php')
        && array_slice($cmd, 2, -1) === ['--serial', 'emulator-5560', '--port', '5038', '--apk']
        && str_ends_with(end($cmd), '/candidate/android/device.apk'), 'Wrong Device test');
    $log = static function (string $dir, object $case, string ...$markers) use ($live) {
        if (!$live) {
            return;
        }
        $path = "$dir/test.log";
        ensure(!is_link($path) && hash_file('sha256', $path) === $case->logSha256, 'Changed emulator log');
        $lines = array_count_values(file($path, FILE_IGNORE_NEW_LINES));
        ensure(array_all($markers, fn($line) => ($lines[$line] ?? 0) === 1), "Missing Android observation: $dir");
    };
    $log("$folder/device/device", $single, 'Android native Device plugin test passed');
    ensure(count((array) $report->cases) === 9, 'Incomplete launcher coverage');
    foreach (['go', 'dev', 'custom'] as $client) {
        foreach (['qr', 'manual', 'protocol'] as $method) {
            $name = "$client-$method";
            $case = $report->cases->$name;
            ensure($case->crash === false, 'Launcher crashed');
            rcInstalledCase($case, $builds->$client);
            $markers = $method === 'protocol' ? ['Incompatible server version diagnosed'] : [
                'Pairing, installed and missing plugin responses, interaction passed',
                'Reload, transport interruption and worker restart retained state; Home restored',
            ];
            $log("$folder/pairing/$name", $case, ...$markers);
            $pairing[] = $name;
        }
    }
    sort($pairing);
    return ['device' => $report->device, 'apk' => array_map(fn($build) => $build->apkSha256, (array) $builds),
        'pairing' => $pairing, 'level' => 'emulator'];
}

function rcInstalled(string $suite, string $commit, string $candidate, string $folder, bool $live = false): array
{
    $kit = "$candidate/release";
    $profiles = "$folder/profiles";
    $report = readJson("$profiles/results.json");
    [$sdk, $packages, $assets] = rcInstalledInventory($kit, $report);
    $input = readJson("$folder/input.json");
    ensure(preg_match('/^[0-9a-f]{40}$/D', $commit) && rcExactMap($input, ['suite' => $suite, 'sha' => $commit,
        'sdk' => $report->sdkSha256, 'catalog' => $report->catalogs[0]->sha256,
        'test' => hash_file('sha256', ROOT . '/tests/ci-installed.sh')]), 'Different installed job');
    ensure($report->profileRunnerSha256 === hash_file('sha256', ROOT . '/tests/acceptance-profiles.php'), 'Stale profile test');
    $result = ['input' => $input, 'profiles' => hash_file('sha256', "$profiles/results.json")];
    $logs = $live ? $profiles : null;
    if ($suite === 'desktop') {
        ensure($report->profiles === ['cli', 'pairing'] && $report->targets === ['linux'], 'Wrong desktop profiles');
        rcVerifyResults($report, ['install', 'profile/cli', 'profile/cli-packages', 'profile/cli-versions', 'profile/cli-runtime',
            'profile/preview-protocol', 'profile/preview-builtin', 'profile/preview-standalone', 'profile/go-launcher']);
        $result += ['cli' => rcCli($report, $logs), 'pairing' => rcPairing($report, "$kit/catalog", $sdk, $logs),
            'idle' => rcIdle(readJson("$folder/idle/observations.json"), $sdk),
            'demo' => rcStudio("$folder/studio/application.zip", $sdk, $assets, $packages), 'deb' => rcStudioDeb("$folder/studio")];
        ensure(!$live || hash_file('sha256', "$folder/studio/application.deb") === $result['deb']->deb, 'Changed Studio DEB');
    } else {
        ensure($suite === 'android' && $report->profiles === ['jvm'] && $report->targets === ['android'], 'Wrong mobile profiles');
        rcVerifyResults($report, ['install', 'profile/jvm-plugins', 'profile/jvm-admob']);
        $apps = "$candidate/android";
        $builds = rcLaunchers($apps, $kit, $sdk, $packages, $assets);
        $result += ['jvm' => rcJvm($report, "$kit/catalog", $logs), 'emulator' => rcEmulator($folder, $apps, $builds, $sdk, $live),
            'device' => hash_file('sha256', "$folder/device/results.json"), 'pairing' => hash_file('sha256', "$folder/pairing/results.json")];
    }
    return $result;
}

if (realpath($argv[0]) === __FILE__) {
    [$suite, $candidate] = array_splice($argv, 1, 2);
    $args = options(['observations', 'sha']);
    ensure(!isset($args[0]), 'Unexpected argument');
    if ($suite === 'projects') {
        $result = rcPublicProjects("$candidate/release", readJson("$candidate/plugins/results.json"));
        echo 'Verified public plugin projects: ', json_encode($result, JSON_THROW_ON_ERROR), "\n";
    } else {
        ensure(in_array($suite, ['desktop', 'android'], true) && isset($args['observations'], $args['sha']),
            'Pass the installed job directory and source commit');
        $result = rcInstalled($suite, $args['sha'], $candidate, $args['observations'], true);
        $path = $args['observations'] . '/verified.json';
        testReport($path, $result);
        echo 'Installed observations SHA-256: ', hash_file('sha256', $path), "\n";
    }
}
