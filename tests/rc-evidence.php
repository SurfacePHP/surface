<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-apple-evidence.php';
require_once ROOT . '/scripts/rc-installed.php';

function rcMutation(Closure $check, object $row, string $field, mixed $value): void
{
    ensure(property_exists($row, $field) && $row->$field !== $value, "Invalid test mutation: $field");
    $before = $row->$field;
    try {
        $row->$field = $value;
        rcRefuse($check);
    } finally {
        $row->$field = $before;
    }
}

function rcTestDesktop(string $work): void
{
    $sdk = "$work/windows.zip";
    rcFixtureZip($sdk, ['surface-core.exe' => 'minimal', 'surface-app.exe' => 'full']);
    $assets = ['windows/x64/surface_plugin_secure_storage.dll' => str_repeat('a', 64)];
    $report = (object) [
        'status' => 'PASS',
        'level' => 'runtime',
        'host' => 'Windows',
        'sdk' => strtoupper(hash_file('sha256', $sdk)),
        'storage' => str_repeat('A', 64),
        'script' => hash_file('sha256', __DIR__ . '/windows-kit.ps1'),
        'fixture' => hash_file('sha256', __DIR__ . '/runtime/secure-storage/app.php'),
        'cases' => [],
    ];
    foreach ([
        'counter' => 'Count: 2',
        'extensions' => 'SQLite result: 42',
        'device' => 'Device: windows',
        'create' => 'Storage result: Created',
        'isolated' => 'Storage result: Isolated',
        'restart-and-remove' => 'Storage result: Removed',
        'absent' => 'Storage result: Isolated',
    ] as $case => $expected) {
        $report->cases[] = (object) (
            compact('case', 'expected')
            + ['status' => 'PASS', 'log' => str_repeat('F', 64), 'executable' => strtoupper(hash('sha256', 'minimal'))]
        );
    }
    $check = fn() => rcWindowsRuntime($report, $sdk, $assets);
    ensure(count($check()['cases']) === 7, 'Missing Windows checks');
    rcMutation($check, $report, 'cases', array_slice($report->cases, 0, -1));
    rcMutation($check, $report->cases[0], 'executable', str_repeat('b', 64));
    rcMutation($check, $report, 'storage', str_repeat('b', 64));
    $assets = [];
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $abi = [
        'system' => 'linux',
        'host' => 'Linux',
        'sdk' => $pins->sdk,
        'level' => 'runtime/ABI',
        'status' => 'PASS',
        'test' => hash_file('sha256', __DIR__ . '/desktop-probes.php'),
        'abi' => hash_file('sha256', __DIR__ . '/package-abi.php'),
    ];
    foreach ($pins->plugins as $slug => $version) {
        $path = ROOT . '/' . publicPluginPath($slug) . '/composer.json';
        $meta = readJson($path)->extra->surfacephp ?? null;
        if (isset($meta->plugin) && in_array('linux', $meta->desktopPlatforms ?? ['linux'], true)) {
            $file = "libsurface_plugin_$meta->plugin.so";
            $sha256 = $assets["linux/$file"] = hash('sha256', $slug);
            $abi['cases'][$slug] = compact('file', 'sha256')
            + ['manifest' => hash_file('sha256', $path), 'status' => 'PASS'];
        }
    }
    writeJson("$work/abi.json", $abi);
    ensure(count(rcDesktopAbi($work, 'linux', $assets, $pins->sdk)['packages']) === 23, 'ABI count mismatch');
    $assets['linux/libsurface_plugin_device.so'] = str_repeat('a', 64);
    rcRefuse(fn() => rcDesktopAbi($work, 'linux', $assets, $pins->sdk), 'Incomplete desktop library set');
}

function rcTestStudio(string $work): void
{
    $sdk = "$work/linux.zip";
    $demo = "$work/application.zip";
    $version = '1.0.0-rc.2';
    $assets = ['linux/libsurface_plugin_device.so' => hash('sha256', 'library')];
    $packages = ['device' => (object) compact('version')];
    rcFixtureZip($sdk, [
        'lib/libphp.so' => 'php',
        'sdk/src/App.php' => 'app',
        'surface-core.bin' => 'bin',
        'app-launcher.sh' => 'exec',
        'sdk-version' => $version,
    ]);
    $files = [
        'surface' => 'exec',
        'surface.bin' => 'bin',
        'app/app.php' => 'Updated linux',
        'lib/plugins/libsurface_plugin_device.so' => 'library',
    ];
    $report = (object) [
        'package' => 'dev.surfacephp.app',
        'version' => '1.0.0',
        'deb' => str_repeat('a', 64),
        'files' => (object) array_map(fn($bytes) => hash('sha256', $bytes), $files),
        'driver' => hash_file('sha256', __DIR__ . '/studio-browser.mjs'),
        'test' => hash_file('sha256', __DIR__ . '/studio-browser.php'),
    ];
    $files += [
        'lib/libphp.so' => 'php',
        'sdk/src/App.php' => 'app',
        'app/composer.json' => json_encode(['provide' => ['surfacephp/surface' => $version]], JSON_THROW_ON_ERROR),
        'app/vendor/composer/installed.json' => json_encode([
            'packages' => [['name' => 'surfacephp/device', 'version' => $version]],
        ], JSON_THROW_ON_ERROR),
    ];
    foreach ($files as $file => $value) {
        $app["Application/$file"] = $value;
    }
    rcFixtureZip($demo, $app, 0100755);
    $check = function () use ($report, $work) {
        writeJson("$work/observations.json", $report);
        return rcStudioDeb($work);
    };
    ensure(
        $check() == $report && rcStudio($demo, $sdk, $assets, $packages) === hash_file('sha256', $demo),
        'Wrong Studio output',
    );
    foreach ([
        'files' => new stdClass(),
        'driver' => str_repeat('b', 64),
        'deb' => '',
        'version' => '2.0.0',
    ] as $key => $bad) {
        rcMutation($check, $report, $key, $bad);
    }
    rcFixtureZip($demo, ['Application/surface.bin' => 'other bin'] + $app, 0100755);
    rcRefuse(fn() => rcStudio($demo, $sdk, $assets, $packages), 'Different Studio binary');
    $source = file_get_contents(ROOT . '/src/App.php');
    $signature = "public static function tick(): ?string\n    {";
    ensure(substr_count($source, $signature) === 1, 'Wrong idle fixture');
    $updated = str_replace(
        $signature,
        $signature . "\n        file_put_contents(getenv('TICK_TRACE'), hrtime(true) . PHP_EOL, FILE_APPEND);",
        $source,
    );
    rcFixtureZip($sdk, ['sdk/src/App.php' => $source, 'surface-core.bin' => 'bin']);
    $idle = (object) [
        'ticks' => 12,
        'idleWindows' => 5,
        'chains' => 2,
        'appClass' => hash('sha256', $source),
        'instrumented' => hash('sha256', $updated),
        'runtime' => hash('sha256', 'bin'),
        'renderer' => (object) [
            'renderer' => 'cairo',
            'disabled' => 'gl,vulkan',
            'software' => false,
            'sapi' => 'embed',
        ],
    ];
    rcIdle($idle, $sdk);
    foreach ([
        'ticks' => 11,
        'idleWindows' => 4,
        'chains' => 0,
        'renderer' => new stdClass(),
        'runtime' => str_repeat('c', 64),
        'instrumented' => $idle->appClass,
    ] as $field => $value) {
        rcMutation(fn() => rcIdle($idle, $sdk), $idle, $field, $value);
    }
}

function rcTestAndroidEvidence(string $work): void
{
    $sdk = "$work/sdk.zip";
    $apps = "$work/candidate/android";
    directory($apps);
    $version = '1.0.0-rc.2';
    rcFixtureZip($sdk, ['sdk-version' => $version, 'surface' => 'cli', 'preview-server.php' => 'server']);
    $builds = new stdClass();
    foreach (['device', 'go', 'custom', 'dev'] as $client) {
        $builds->$client = (object) [
            'apkSha256' => hash('sha256', $client),
            'versionName' => $version,
            'versionCode' => 2000102,
        ];
    }
    writeJson("$apps/results.json", $builds);
    $machine = ['host' => 'Linux test', 'device' => 'sdk_gphone64_x86_64'];
    $case = static function ($client, $name, ...$lines) use ($work, $builds) {
        directory("$work/$name");
        $path = "$work/$name/test.log";
        file_put_contents($path, implode("\n", $lines) . "\n");
        return rcChange($builds->$client, [
            'status' => 'PASS',
            'exit' => 0,
            'seconds' => 5.1,
            'crash' => false,
            'versionPinned' => true,
            'logSha256' => hash_file('sha256', $path),
        ]);
    };
    $device = $case('device', 'device/device', 'Android native Device plugin test passed');
    $device->testSha256 = hash_file('sha256', __DIR__ . '/android-device.php');
    $device->command = [
        'php',
        '/src/tests/android-device.php',
        '--serial',
        'emulator-5560',
        '--port',
        '5038',
        '--apk',
        "$apps/device.apk",
    ];
    rcInstalledCase($device, $builds->device);
    foreach ([
        'crash' => true,
        'exit' => 1,
        'apkSha256' => str_repeat('c', 64),
        'versionPinned' => false,
        'versionName' => '1.0.0-rc.1',
        'versionCode' => 2000101,
        'status' => 'FAIL',
        'logSha256' => '',
        'seconds' => 0,
    ] as $k => $v) {
        rcMutation(fn() => rcInstalledCase($device, $builds->device), $device, $k, $v);
    }
    writeJson("$work/device/results.json", $machine + ['cases' => compact('device'), 'providerSha256' => null]);
    $report = (object) (
        $machine
        + [
            'sdk' => $version,
            'sdkSha256' => hash('sha256', 'cli'),
            'serverSha256' => hash('sha256', 'server'),
            'manifestSha256' => hash_file('sha256', "$apps/results.json"),
            'testSha256' => hash_file('sha256', __DIR__ . '/android-pairing.php'),
            'projectSha256' => hash_file('sha256', __DIR__ . '/runtime/pairing/app.php'),
            'cases' => new stdClass(),
        ]
    );
    foreach (['go', 'dev', 'custom'] as $client) {
        foreach (['qr', 'manual', 'protocol'] as $method) {
            $name = "$client-$method";
            $lines = $method === 'protocol'
                ? ['Incompatible server version diagnosed']
                : [
                    'Pairing, installed and missing plugin responses, interaction passed',
                    'Reload, transport interruption and worker restart retained state; Home restored',
                ];
            $report->cases->$name = $case($client, "pairing/$name", ...$lines);
        }
    }
    $verify = function () use ($work, $report, $apps, $builds, $sdk) {
        writeJson("$work/pairing/results.json", $report);
        return rcEmulator($work, $apps, $builds, $sdk, true);
    };
    ensure(count($verify()['pairing']) === 9, 'Wrong launcher count');
    foreach (['manifestSha256', 'projectSha256', 'sdkSha256', 'serverSha256', 'device'] as $key) {
        rcMutation($verify, $report, $key, str_repeat('a', 64));
    }
    rcMutation($verify, $report->cases->{'custom-manual'}, 'apkSha256', $builds->go->apkSha256);
    $path = "$work/pairing/go-qr/test.log";
    file_put_contents($path, 'incomplete');
    rcRefuse($verify, 'Changed emulator log');
    $report->cases->{'go-qr'}->logSha256 = hash_file('sha256', $path);
    rcRefuse($verify, 'Missing Android observation');
}

function rcTestCommand(array $argv, string $cwd = '/tmp'): object
{
    return (object) (compact('argv', 'cwd') + ['exit' => 0, 'stdoutSha256' => str_repeat('e', 64)]);
}

function rcTestProjects(): void
{
    $cli = '/tmp/Установка SDK/surface';
    $sdk = dirname($cli);
    $php = ["$sdk/php.bin", '-n'];
    $plugins = [...$php, "$sdk/plugins.php"];
    $project = '/tmp/case-123/Проект Ω';
    $bundle = '/tmp/case-123/Standalone bundle';
    $selected = ['admob', 'device'];
    $libs = ['linux/libsurface_plugin_device.so' => str_repeat('a', 64)];
    $tests = (object) ['install' => (object) ['commands' => [null, rcTestCommand([$cli, '--version'])]]];
    $row = static function ($key, ...$commands) use ($cli, $tests, $project) {
        $calls = array_map(fn($args) => rcTestCommand(
            $args,
            array_slice($args, 0, 2) === [$cli, 'plugin'] ? $project : '/tmp',
        ), $commands);
        $tests->{"$key/combined"} = (object) ['status' => 'PASS', 'commands' => $calls];
        return $calls;
    };
    $features = [...$plugins, 'features', $project];
    $add = $row('composer', [$cli, 'new', $project], [$cli, 'plugin', 'add', ...$selected], $features);
    $remove = $row('remove', [$cli, 'plugin', 'remove', ...$selected], $features, [...$plugins, 'discover', $project]);
    $linux = $row(
        'linux',
        [$cli, 'check', $project],
        [$cli, 'build', $project, $bundle],
        ["$bundle/surface", '--check'],
        [
            '/usr/bin/php',
            '-d',
            'ffi.enable=1',
            '/src/tests/package-abi.php',
            "$bundle/lib/plugins/libsurface_plugin_device.so",
            'device',
        ],
    );
    foreach ([
        'android' => [...$plugins, 'discover'],
        'ios' => [...$php, "$sdk/mobile.php", 'ios-link'],
    ] as $name => $tool) {
        $cmd = [$cli, 'check', $project, '--platform', $name];
        $calls = $row($name, $cmd, $cmd, [...$tool, $project]);
        $tests->{"$name/combined"}->level = 'analysis';
        $calls[0]->exit = 1;
        $calls[0]->expectedError = 'Missing or invalid SURFACE_ADMOB_APP_ID';
    }
    $verify = function () use ($tests, $selected, $libs) {
        rcProjectCommands($tests, 'combined', $selected, $libs);
        foreach ($tests as $key => $test) {
            if ($key !== 'install') {
                rcCheckedCommands($test);
            }
        }
    };
    $verify();
    foreach ([
        [$add[1], 'cwd', '/tmp'],
        [$add[1], 'argv', [$cli, 'plugin', 'add', 'device']],
        [$remove[0], 'argv', $add[1]->argv],
        [$linux[2], 'argv', [$cli, 'check', $project]],
        [$linux[3], 'argv', [...array_slice($linux[3]->argv, 0, -1), 'camera']],
        [$linux[3], 'cwd', '/elsewhere'],
        [$calls[0], 'exit', 0],
        [$calls[0], 'expectedError', 'Unknown plugin'],
    ] as $change) {
        rcMutation($verify, ...$change);
    }
    foreach (['android', 'ios', 'linux'] as $target) {
        $case = $tests->{"$target/combined"};
        rcMutation($verify, $case, 'commands', array_slice($case->commands, 1));
    }
    $selected = ['admob', 'archive', 'device', 'websocket'];
    $add[1]->argv = [$cli, 'plugin', 'add', ...$selected];
    $remove[0]->argv = [$cli, 'plugin', 'remove', ...$selected];
    $checkMobile = fn() => rcProjectCommands($tests, 'combined', $selected, $libs);
    $checkMobile();
    foreach (['android', 'ios'] as $target) {
        $case = $tests->{"$target/combined"};
        rcMutation($checkMobile, $case, 'level', 'analysis/negative');
        rcMutation($checkMobile, $case, 'commands', [$case->commands[0]]);
        rcMutation($checkMobile, $case->commands[0], 'expectedError', 'surfacephp/websocket requires ext-openssl');
        $case->unavailable = ['surfacephp/archive requires ext-zip'];
        rcRefuse($checkMobile);
        unset($case->unavailable);
    }
    $android = $tests->{'android/combined'};
    $android->level = 'build';
    $apk = dirname($project) . '/combined.apk';
    $tools = '/opt/android-sdk/build-tools/36.0.0';
    foreach ([
        [$cli, 'build', $project, $apk, '--platform', 'android'],
        ["$tools/apksigner", 'verify', $apk],
        ["$tools/aapt", 'dump', 'badging', $apk],
        ["$tools/aapt", 'dump', 'permissions', $apk],
        ["$tools/aapt", 'dump', 'xmltree', $apk, 'AndroidManifest.xml'],
    ] as $args) {
        $android->commands[] = rcTestCommand($args);
    }
    $checkApk = fn() => rcProjectCommands($tests, 'combined', $selected, $libs, true);
    $checkApk();
    rcRefuse($checkMobile);
    rcMutation($checkApk, $android, 'commands', array_slice($android->commands, 0, -1));
    rcMutation($checkApk, $android->commands[4], 'argv', ["$tools/apksigner", 'verify', '/tmp/other.apk']);
    rcMutation($checkApk, $android->commands[5], 'argv', ["$tools/aapt", 'dump', 'permissions', $apk]);
    $runtime = str_repeat('2', 64);
    $version = '1.0.0-rc.6';
    $metadata = ['background-tasks' => new stdClass(), 'push' => new stdClass(), 'speech' => new stdClass()];
    $receipt = (object) [
        'level' => 'build',
        'versionName' => $version,
        'versionCode' => androidVersionCode($version),
        'compressedRuntimeSha256' => $runtime,
        'apkSha256' => str_repeat('f', 64),
        'bytes' => 100,
        'dexCount' => 1,
        'services' => 1,
        'permissions' => [
            'android.permission.INTERNET',
            'android.permission.POST_NOTIFICATIONS',
            'android.permission.RECORD_AUDIO',
        ],
        'mergedPermissions' => [],
        'extraJni' => (object) ['arm64-v8a' => [], 'x86_64' => []],
    ];
    $checkStock = fn() => rcStockApk($receipt, $metadata, $version, $runtime);
    $checkStock();
    foreach ([
        'versionCode' => 1,
        'versionName' => '0.0.0',
        'level' => 'analysis',
        'compressedRuntimeSha256' => $receipt->apkSha256,
        'apkSha256' => '',
        'bytes' => 0,
        'dexCount' => 0,
        'services' => 0,
        'permissions' => array_slice($receipt->permissions, 1),
        'mergedPermissions' => ['android.permission.READ_CONTACTS'],
        'extraJni' => (object) ['x86_64' => []],
    ] as $field => $value) {
        rcMutation($checkStock, $receipt, $field, $value);
    }
    $child = rcTestCommand(['sh', 'test.sh']);
    $install = (object) ['commands' => [$child], 'status' => 'PASS'];
    $report = (object) ['tests' => (object) compact('install'), 'counts' => (object) ['PASS' => 1]];
    $verify = fn() => rcVerifyResults($report, ['install']);
    $verify();
    rcRefuse(fn() => rcVerifyResults($report, ['install', 'profile/cli']));
    foreach ([
        ['exit' => -15],
        ['interrupted' => true],
        ['stdoutSha256' => 'bad'],
        ['argv' => []],
        ['exit' => 1, 'expectedError' => 'Install failed'],
    ] as $update) {
        rcMutation($verify, $install, 'commands', [rcChange($child, $update)]);
    }
}

function rcTestMirrors(string $work): void
{
    $catalog = "$work/catalog";
    directory("$catalog/packages");
    $fixture = hash_file('sha256', __DIR__ . '/runtime/package/app.php');
    $version = '1.0.0-rc.2';
    foreach (['dev-client', 'device', 'editor'] as $slug) {
        $manifest = ['name' => "surfacephp/$slug", 'version' => $version];
        if ($slug !== 'dev-client') {
            $manifest['extra']['surfacephp'] = $slug === 'device' ? ['plugin' => 'device'] : ['features' => ['editor']];
        }
        $file = "$catalog/packages/$slug-$version.zip";
        rcFixtureZip($file, ['composer.json' => json_encode($manifest, JSON_THROW_ON_ERROR), 'README.md' => 'Test']);
        $packages[$slug] = (object) ['version' => $version, 'sha256' => hash_file('sha256', $file)];
    }
    [$entries, $count] = rcPackageInventory($catalog, $packages, array_keys($packages));
    ensure($count === 6 && (array) $entries['dev-client'] === [], 'Wrong package count');
    $installation = (object) [
        'packages' => array_keys($packages),
        'fixtureSha256' => $fixture,
        'verifiedFiles' => 6,
        'features' => ['editor'],
    ];
    $verify = fn() => rcInstallation($installation, $entries, $count);
    $verify();
    foreach ([
        'verifiedFiles' => 5,
        'fixtureSha256' => str_repeat('0', 64),
        'features' => [],
        'packages' => ['device'],
    ] as $key => $bad) {
        rcMutation($verify, $installation, $key, $bad);
    }
    foreach (['version' => '0.0.0', 'sha256' => str_repeat('d', 64)] as $field => $bad) {
        rcMutation(fn() => rcPackageInventory($catalog, $packages, ['device']), $packages['device'], $field, $bad);
    }
    rcRefuse(fn() => rcPackageInventory($catalog, $packages, ['../device']));
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $packages = [];
    foreach ((array) $pins->plugins + ['dev-client' => $pins->{'dev-client'}] as $slug => $version) {
        $file = "$catalog/packages/$slug-$version.zip";
        $manifest = ['name' => "surfacephp/$slug", 'version' => $version, 'extra' => ['surfacephp' => new stdClass()]];
        rcFixtureZip($file, ['composer.json' => json_encode($manifest, JSON_THROW_ON_ERROR)]);
        $packages[$slug] = (object) ['version' => $version, 'sha256' => hash_file('sha256', $file)];
    }
    foreach (['app.php', 'Servers.php', 'tests/launcher.php'] as $file) {
        $sources[$file] = hash_file('sha256', ROOT . "/apps/surface-go/$file");
    }
    $names = array_keys(stockGoPackages($packages));
    sort($names);
    $go = (object) [
        'goSources' => (object) $sources,
        'inputs' => (object) ['/tmp/Go/tests/launcher.php' => $sources['tests/launcher.php']],
        'installation' => (object) [
            'packages' => $names,
            'fixtureSha256' => $fixture,
            'verifiedFiles' => 33,
            'features' => [],
        ],
    ];
    $verify = fn() => rcGoLaunch($go, $packages, $pins->sdk, $catalog);
    ensure(count($verify()) === 33, 'Missing Go packages');
    rcMutation($verify, $go->goSources, 'Servers.php', str_repeat('f', 64));
    rcMutation($verify, $go->installation, 'packages', array_values(array_diff($names, ['device'])));
    rcMutation($verify, $packages['device'], 'version', '0.0.0');
}

function rcFixtureProfile(string $work, string $name, string $script, array $args, string $text): object
{
    $argv = [
        'bash',
        '/src/tests/loopback-only.sh',
        $script === 'cli.sh' ? 'bash' : '/usr/bin/php',
        "/src/tests/$script",
        ...$args,
    ];
    $cmd = rcTestCommand($argv, '/src');
    $cmd->log = "profiles/$name.log";
    $cmd->stdoutSha256 = hash('sha256', $text);
    file_put_contents("$work/$cmd->log", $text);
    foreach ([$argv[1], $argv[3]] as $path) {
        $inputs[$path] = hash_file('sha256', __DIR__ . '/' . basename($path));
    }
    return (object) ['status' => 'PASS', 'level' => 'runtime', 'commands' => [$cmd], 'inputs' => (object) $inputs];
}

function rcTestProfiles(string $work): void
{
    directory("$work/profiles");
    $cli = '/tmp/sdk/surface';
    $tests = (object) ['install' => (object) ['commands' => [null, rcTestCommand([$cli, '--version'])]]];
    $report = (object) compact('tests');
    $guards = [
        'sdk: sync',
        'sdk: remove clipboard',
        'sdk: add files',
        'sdk: update',
        'sdk: update --dry-run',
        'package: add device',
        'package: add surfacephp/device',
        'lock: sync',
        'lock: add device',
        'lock: remove clipboard',
    ];
    $markers = 'PASS ' . implode("\nPASS ", $guards) . "\n";
    foreach ([
        'cli' => ['cli.sh', "CLI smoke tests passed\n"],
        'cli-packages' => [
            'local-plugins.php',
            "Offline catalog, Composer versions, edit protection, state migration, removal and recovery passed\n",
        ],
        'cli-versions' => ['local-version-guard.php', $markers],
        'cli-runtime' => [
            'linux-runtime.php',
            "Verified ELF dependencies, stripping, packed relocations and Web marker\n",
        ],
    ] as $key => [$script, $text]) {
        $tests->{"profile/$key"} = rcFixtureProfile($work, $key, $script, [$cli], $text);
    }
    $verify = fn() => rcCli($report, $work);
    ensure(count($verify()) === 4, 'Missing CLI evidence');
    $cmd = $tests->{'profile/cli-versions'}->commands[0];
    foreach ([4 => '/old-sdk/surface', 2 => 'echo'] as $i => $bad) {
        rcMutation($verify, $cmd, 'argv', array_replace($cmd->argv, [$i => $bad]));
    }
    $path = "$work/$cmd->log";
    file_put_contents(
        $path,
        "Loading composer repositories with package information\nGenerating autoload files\n$markers",
    );
    $cmd->stdoutSha256 = hash_file('sha256', $path);
    ensure(count($verify()) === 4, 'Composer output affected CLI results');
    foreach (["PASS sdk: sync\n$markers", "FAIL sdk: sync (exit 0)\n$markers", "PASS sdk: sync\n"] as $bad) {
        file_put_contents($path, $bad);
        rcRefuse($verify, 'Different profile output');
        $cmd->stdoutSha256 = hash_file('sha256', $path);
        rcRefuse($verify, 'Missing or conflicting');
    }
    $catalog = "$work/catalog";
    foreach (['jvm-plugins' => JVM_PLUGINS, 'jvm-admob' => ['admob']] as $key => $slugs) {
        $main = $key === 'jvm-plugins';
        $stem = $main ? 'android' : 'admob';
        $script = "$stem-callbacks.php";
        $test = __DIR__ . ($main ? '/AndroidCallbacks.java' : '/AdMobCallbacks.java');
        $inputs = [
            $test,
            __DIR__ . "/$script",
            __DIR__ . '/jvm-fixtures.php',
            __DIR__ . "/$stem.java.txt",
            ROOT . '/platform/android/SurfacePlugin.java',
        ];
        foreach ($slugs as $slug) {
            $java = preg_grep('/\.java$/D', iterator_to_array(filesIn(ROOT . "/plugins/$slug/android")));
            array_push($inputs, ...array_values($java));
            $version = '1.0.0-rc.2';
            $file = "$catalog/packages/$slug-$version.zip";
            $manifest = [
                'name' => "surfacephp/$slug",
                'version' => $version,
                'extra' => ['surfacephp' => new stdClass()],
            ];
            rcFixtureZip($file, ['composer.json' => json_encode($manifest, JSON_THROW_ON_ERROR)]);
            $packages["surfacephp/$slug"] = ['version' => $version, 'sha256' => hash_file('sha256', $file)];
        }
        $lines = array_map(fn($path) => basename($path) . ' ' . hash_file('sha256', $path), $inputs);
        $args = [];
        if ($main) {
            preg_match_all('/^\s*scenario\("([^"]+)"/m', file_get_contents($test), $cases);
            $lines = [
                ...$lines,
                ANDROID_JSON_PIN,
                ZXING_PIN,
                ...array_map(fn($s) => "PASS $s", $cases[1]),
                '412 calls, 412 completions, 0 failed scenarios',
            ];
            $args = ['/tmp/android-json.jar', '--sdk', '/android', '--zxing', '/tmp/sdk/android/zxing-core-3.5.3.jar'];
        } else {
            $lines[] = '34 AdMob operations, exactly one completion each, no pending deadlines';
        }
        $project = "/tmp/$key";
        $row = rcFixtureProfile(
            $work,
            $key,
            $script,
            [...$args, '--source', "$project/vendor/surfacephp"],
            implode("\n", $lines) . "\n",
        );
        $row->level = 'unit/mock';
        $row->packages = $slugs;
        $row->installation = (object) [
            'packages' => $slugs,
            'verifiedFiles' => count($slugs),
            'features' => [],
            'fixtureSha256' => hash_file('sha256', __DIR__ . '/runtime/package/app.php'),
        ];
        $row->calls = $row->completions = $main ? 412 : 34;
        if ($main) {
            $row->androidJsonSha256 = ANDROID_JSON_PIN;
            $row->zxingSha256 = ZXING_PIN;
            $row->scenarios = count($cases[1]);
        }
        array_unshift(
            $row->commands,
            rcTestCommand([$cli, 'new', $project]),
            rcTestCommand([$cli, 'plugin', 'add', ...$slugs], $project),
            rcTestCommand(['/tmp/sdk/php.bin', '-n', '/tmp/sdk/plugins.php', 'features', $project]),
        );
        $tests->{"profile/$key"} = $row;
    }
    writeJson("$catalog/catalog.json", compact('packages'));
    $report->catalogs = [(object) ['sha256' => hash_file('sha256', "$catalog/catalog.json")]];
    $verify = fn() => rcJvm($report, $catalog, $work);
    ensure(count($verify()) === 2, 'Missing JVM evidence');
    $plugins = $tests->{'profile/jvm-plugins'};
    $cmd = $row->commands[3];
    foreach ([[$cmd, 5], [$cmd, 3], [$row->commands[1], 3], [$row->commands[2], 2], [$plugins->commands[3], 8]] as [
        $call,
        $index,
    ]) {
        rcMutation($verify, $call, 'argv', array_replace($call->argv, [$index => '/different']));
    }
    foreach ([
        'calls' => 413,
        'androidJsonSha256' => str_repeat('0', 64),
        'scenarios' => 1,
        'level' => 'emulator',
    ] as $key => $bad) {
        rcMutation($verify, $plugins, $key, $bad);
    }
    file_put_contents("$work/$cmd->log", end($lines));
    $cmd->stdoutSha256 = hash_file('sha256', "$work/$cmd->log");
    rcRefuse($verify, 'Stale installed JVM test input');
}

$work = workspace('rc-evidence');
rcTestMac();
rcTestIos();
rcTestSimulator();
rcTestDesktop($work);
rcTestStudio($work);
rcTestAndroidEvidence($work);
rcTestProjects();
rcTestMirrors($work);
rcTestProfiles($work);
echo "PASS: synthetic Apple, desktop, Studio, SDK, CLI, JVM, Android emulator and installed project evidence\n";
