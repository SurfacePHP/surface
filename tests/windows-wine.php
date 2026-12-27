<?php

declare(strict_types=1);

require_once __DIR__ . '/windows-assets.php';
require_once __DIR__ . '/private-display.php';
require_once __DIR__ . '/acceptance-process.php';
require_once ROOT . '/scripts/rc-archive.php';

const VC_SHA = 'cc0ff0eb1dc3f5188ae6300faef32bf5beeba4bdd6e8e445a9184072096b713b';

const WINE_SDK = 'C:\Surface SDK';

const WINE_SHELL = ['wine', 'cmd.exe', '/d', '/c', 'surface.cmd'];

const WINE_PHP = ['wine', WINE_SDK . '\php.exe'];

const WINE_HOST = ['wine', WINE_SDK . '\surface-native.exe'];

function wineRuntime(string $file, string $drive, array &$env): array
{
    $budget = new RcStream();
    ensure($budget->digest($file) === VC_SHA, 'Expected VC_redist.x64.exe 14.44.35211.0');
    $bytes = file_get_contents($file);
    ensure(preg_match_all('/MSCF\x00{4}/', $bytes, $matches, PREG_OFFSET_CAPTURE) === 2, 'Unexpected VC cabinets');
    $offset = $matches[0][1][1];
    $length = unpack('V', $bytes, $offset + 8)[1];
    ensure($length > 0 && ($offset + $length) <= strlen($bytes), 'Invalid VC cabinet');
    $cab = "$drive/runtime.cab";
    file_put_contents($cab, substr($bytes, $offset, $length));
    unset($bytes);
    $minimum = testProcess(['bsdtar', '-xOf', $cab, 'a12'], 20, $drive, $env)[1];
    file_put_contents($cab, $minimum);
    $libs = [];
    foreach (['vcruntime140', 'vcruntime140_1', 'msvcp140', 'msvcp140_1', 'msvcp140_2'] as $name) {
        $dest = "$drive/windows/system32/$name.dll";
        $data = testProcess(['bsdtar', '-xOf', $cab, "$name.dll_amd64"], 20, $drive, $env)[1];
        ensure(
            str_starts_with($data, 'MZ') && !is_link($dest) && realpath(dirname($dest)) === dirname($dest),
            'Invalid runtime DLL',
        );
        $tmp = fopen("$dest.tmp", 'xb');
        ensure(fwrite($tmp, $data) === strlen($data), 'Short DLL write');
        fclose($tmp);
        rename("$dest.tmp", $dest);
        $libs[$name] = hash_file('sha256', $dest);
    }
    unlink($cab);
    $env['WINEDLLOVERRIDES'] .= ';' . implode(',', array_keys($libs)) . '=n';
    return ['version' => '14.44.35211.0', 'installerSha256' => VC_SHA, 'dlls' => $libs];
}

function wineStage(array $args, string $drive, array &$report): void
{
    $folder = "$drive/Test";
    $dlls = "$folder/libraries";
    directory($dlls);
    directory("$folder/data");
    $files = [];
    if (isset($args['release-assets'])) {
        $files = windowsReleaseAssets($args['sdk'], $args['release']);
        $report['releaseAssets'] = hash_file('sha256', $args['sdk'] . '/plugin-assets.json');
    }
    foreach ($args['assets'] as $source) {
        $results = readJson("$source/results.json")->results;
        foreach (glob("$source/windows/x64/*.dll") as $path) {
            $name = basename($path);
            ensure(
                !isset($files[$name])
                && !is_link($path)
                && preg_match('/^surface_plugin_([a-z0-9_]+)\.dll$/D', $name, $m),
                'Invalid or duplicate DLL',
            );
            $item = $results->{'windows/' . str_replace('_', '-', $m[1])};
            ensure($item->status === 'PASS' && $item->library === $name, 'Missing successful Windows build');
            $files[$name] = [$path, $item->librarySha256];
        }
    }
    ensure($files !== [], 'No libraries');
    foreach ($files as $name => [$path, $digest]) {
        copy($path, "$dlls/$name");
        ensure(hash_file('sha256', "$dlls/$name") === $digest, "Changed DLL: $name");
        $report['libraries'][$name] = $digest;
    }
    $php = $args['php'];
    copy("$php/ext/php_ffi.dll", "$folder/php_ffi.dll");
    copy(__DIR__ . '/windows-dll.php', "$folder/windows-dll.php");
    $sdk = "$drive/Surface SDK";
    if (isset($args['sdk'])) {
        copyTree($args['sdk'], $sdk);
        if (isset($args['hosts'])) {
            $report['hostOverride'] = $args['hosts'];
            foreach ([
                'surface' => 'surface-native',
                'surface-full' => 'surface-app',
                'surface-core' => 'surface-core',
            ] as $old => $new) {
                copy($args['hosts'] . "/$old.exe", "$sdk/$new.exe");
            }
        }
        foreach (glob("$sdk/*.exe") as $file) {
            $report['sdk'][basename($file)] = hash_file('sha256', $file);
        }
    } else {
        mkdir($sdk, 0700);
        foreach (["$php/php.exe", ...glob("$php/*.dll")] as $file) {
            copy($file, "$sdk/" . basename($file));
        }
    }
}

function wineCustom(array $args, string $drive, array &$report, Closure $check): array
{
    $example = $args['example'];
    $metadata = "$example/scenario.json";
    $scenario = readJson($metadata);
    $slugs = $scenario->packages;
    $steps = $scenario->actions;
    ensure(
        $slugs
        && $steps
        && array_is_list($steps)
        && array_is_list($slugs)
        && $slugs === array_unique($slugs)
        && array_all($slugs, fn($name) => preg_match('/^[a-z][a-z0-9-]+$/D', $name))
        && array_all($steps, fn($step) => preg_match('/^[A-Za-z0-9]+$/D', $step)),
        'Invalid example',
    );
    $report['example'] = [
        'scenario' => hash_file('sha256', $metadata),
        'app' => hash_file('sha256', "$example/app.php"),
        'operations' => hash_file('sha256', __DIR__ . '/runtime/operations.php'),
    ];
    $settings = ['SURFACE_APP_ID' => 'dev.surfacephp.testexample'];
    $pins = (array) readJson("$drive/Local Kit/catalog/catalog.json")->packages;
    if (isset($args['additional'])) {
        $extra = "$drive/Additional Packages";
        copyTree($args['additional'], $extra);
        $more = (array) readJson("$extra/catalog.json")->packages;
        ensure(!array_intersect_key($pins, $more), 'Overlapping catalogs');
        $pins += $more;
        $report['example']['catalog'] = hash_file('sha256', "$extra/catalog.json");
        $settings += [
            'SURFACE_PLUGIN_CATALOG' => 'C:\Additional Packages',
            'SURFACE_PLUGIN_CATALOG_SHA256' => $report['example']['catalog'],
        ];
    }
    $sdk = "$drive/Surface SDK";
    $target = "$drive/Custom";
    ensure(
        $check('new-example', [...WINE_SHELL, 'new', 'C:\Custom'], ['Created'], $sdk),
        'Custom project creation failed',
    );
    copy("$example/app.php", "$target/app.php");
    copy(__DIR__ . '/runtime/operations.php', "$target/operations.php");
    ensure(
        $check(
            'install-example',
            ['wine', 'cmd.exe', '/d', '/c', WINE_SDK . '\surface.cmd', 'plugin', 'add', ...$slugs],
            ['Local packages installed: ' . count($slugs)],
            $target,
            $settings,
        ),
        'Custom package installation failed',
    );
    $rows = readJson("$target/vendor/composer/installed.json")->packages;
    $resolved = array_column($rows, 'version', 'name');
    ensure(count($rows) === count($slugs) && count($resolved) === count($slugs), 'Wrong example package count');
    $selected = [];
    foreach ($slugs as $slug) {
        ensure($resolved["surfacephp/$slug"] === $pins["surfacephp/$slug"]->version, "Wrong version: $slug");
        $dll = 'surface_plugin_' . str_replace('-', '_', $slug) . '.dll';
        if (isset($report['libraries'][$dll])) {
            $selected[] = $dll;
        }
    }
    sort($selected);
    $report['example']['packages'] = $resolved;
    $check('check-example', [...WINE_SHELL, 'check', 'C:\Custom'], ['Ready'], $sdk, $settings);
    ensure(
        $check(
            'build-example',
            [...WINE_SHELL, 'build', 'C:\Custom', 'C:\Additional'],
            ['Native app installed'],
            $sdk,
            $settings,
        ),
        'Custom build failed',
    );
    return ['', 'surface-core.exe', $selected, $steps];
}

function winePortable(string $drive, array $examples, array $report, array &$env, Closure $check): void
{
    foreach ([
        'Example',
        'Surface SDK',
        'Local Kit',
        'MovedCounter',
        'Test/selected',
        'Test/libraries',
        'Custom',
        'Additional Packages',
    ] as $name) {
        if (is_dir("$drive/$name")) {
            removeTree("$drive/$name");
        }
    }
    foreach ([
        'SURFACE_AUTOLOAD',
        'SURFACE_PLUGIN_DIR',
        'PHPRC',
        'SURFACE_PHP_EXTENSION_DIR',
        'SURFACE_LOCAL_RELEASE',
        'SURFACE_APP_ID',
        'SURFACE_DATA_DIR',
        'WINEPATH',
    ] as $name) {
        unset($env[$name]);
    }
    $folder = "$drive/Test";
    foreach ($examples as $name => $example) {
        [$marker, $host, $plugins] = $example;
        $dir = "$drive/$name";
        ensure(
            hash_file('sha256', "$dir/app.exe") === $report['sdk'][$host]
            && array_values(array_diff(scandir("$dir/app-plugins"), ['.', '..'])) === $plugins
            && !file_exists("$dir/app/.env.local")
            && !file_exists("$dir/app/.surface"),
            "Wrong standalone contents: $name",
        );
        foreach ($plugins as $dll) {
            ensure(
                hash_file('sha256', "$dir/app-plugins/$dll") === $report['libraries'][$dll],
                "Changed portable DLL: $dll",
            );
        }
        $moved = "$drive/Standalone $name";
        rename($dir, $moved);
        $cmd = ['wine', "C:\\Standalone $name\\app.exe", '--check'];
        if ($name === 'Additional') {
            ensure(hash_file('sha256', "$moved/app/app.php") === $report['example']['app'], 'Changed example');
            foreach ($example[3] as $i => $step) {
                $check("example-$i-$step", $cmd, ["$step verified"], $folder, ['SURFACE_OPERATION_PROBE' => $step]);
            }
        } elseif ($name === 'Storage') {
            $identity = trim(file_get_contents("$moved/app-id"));
            ensure($identity === 'dev.surfacephp.teststorage', 'Wrong storage application ID');
            foreach ([
                ['create', 'Created'],
                ['absent', 'Isolated'],
                ['remove', 'Removed'],
                ['absent', 'Isolated'],
            ] as $i => [$op, $response]) {
                file_put_contents("$moved/app-id", $identity . ($i === 1 ? '.other' : '') . "\n");
                $check("storage-$i-$op", $cmd, ["$marker $response"], $folder, ['SURFACE_STORAGE_PROBE' => $op]);
            }
        } else {
            $check("portable-$name", $cmd, [$marker], $folder);
            $check("cmd-$name", ['wine', 'cmd.exe', '/d', '/c', 'run.cmd', '--check'], [$marker], $moved);
            copy(__DIR__ . '/runtime/app.php', "$moved/app/app.php");
            $check("extensions-$name", $cmd, ['Embedded PHP 8.5.12: SurfacePHP'], $folder);
        }
        rename("$moved/app/app.php", "$moved/app/renamed.php");
        $check("broken-$name", $cmd, ['package is incomplete'], $folder, reject: true);
    }
}

function wineProjects(array $args, string $drive, array &$report, array &$env, Closure $check): void
{
    $sdk = "$drive/Surface SDK";
    $folder = "$drive/Test";
    $release = $args['release'];
    $kit = "$drive/Local Kit";
    mkdir($kit, 0700);
    foreach (glob("$release/windows-x64-*.dll") as $asset) {
        copy($asset, "$kit/" . basename($asset));
    }
    copyTree("$release/catalog", "$kit/catalog");
    $catalog = readJson("$kit/catalog/catalog.json");
    ensure($catalog->sdk === trim(file_get_contents("$sdk/sdk-version")), 'Wrong Wine catalog SDK');
    $env['SURFACE_LOCAL_RELEASE'] = 'C:\Local Kit';
    $portable = isset($args['portable']);
    $examples = [];
    if ($portable) {
        if ($check('unicode-new', [...WINE_SHELL, 'new', 'C:\Demo Ω'], ['Created'], $sdk)) {
            ensure(is_file("$drive/Demo Ω/app.php"), 'Windows project name was changed');
            $check('unicode-check', [...WINE_SHELL, 'check', 'C:\Demo Ω'], ['Count: 2'], $sdk);
        }
        ensure($check('new', [...WINE_SHELL, 'new', 'C:\Counter'], ['Created'], $sdk), 'Cannot create Counter');
        $check('new-again', [...WINE_SHELL, 'new', 'C:\Counter'], ['already exists'], $sdk, reject: true);
        $check('check', [...WINE_SHELL, 'check', 'C:\Counter'], ['Count: 2'], $sdk);
        $build = [...WINE_SHELL, 'build', 'C:\Counter'];
        if ($check('build', [...$build, 'C:\Plain'], ['Native app installed'], $sdk)) {
            $examples['Plain'] = ['Count: 2', 'surface-core.exe', []];
            $duplicate = version_compare($catalog->sdk, '1.0.0-rc.3', '>=')
                ? 'new path outside the project'
                : 'new directory';
            $check('build-again', [...$build, 'C:\Plain'], [$duplicate], $sdk, reject: true);
            $check('build-inside', [...$build, 'C:\Counter\export'], ['outside the project'], $sdk, reject: true);
            $check(
                'sign-invalid',
                [...$build, 'C:\Signed', '--release'],
                ['SURFACE_WINDOWS_CERT_THUMBPRINT'],
                $sdk,
                reject: true,
            );
            $check(
                'build-platform',
                [...$build, 'C:\Wrong', '--platform', 'other'],
                ['Expected windows'],
                $sdk,
                reject: true,
            );
            foreach (['Counter/export', 'Signed', 'Wrong'] as $path) {
                ensure(!file_exists("$drive/$path"), 'Incomplete installation after rejected build');
            }
        }
        rename("$drive/Counter", "$drive/MovedCounter");
    }
    $project = "$drive/Example";
    copyTree("$sdk/templates", $project);
    $local = [...WINE_PHP, WINE_SDK . '\local-plugins.php'];
    $check(
        'catalog',
        [...$local, 'list'],
        ['surfacephp/device ' . $catalog->packages->{'surfacephp/device'}->version],
        $project,
    );
    if ($check('install', [...$local, 'add', 'device'], ['Local packages installed: 1'], $project)) {
        $check(
            'selection',
            [
                ...WINE_PHP,
                WINE_SDK . '\plugins.php',
                'stage',
                'C:\Example',
                'windows/x64',
                'C:\Test\selected',
                WINE_SDK . '\plugins',
            ],
            [],
            $project,
        );
        $device = 'surface_plugin_device.dll';
        ensure(
            hash_file('sha256', "$folder/selected/$device") === $report['libraries'][$device],
            'Wrong library selection',
        );
        file_put_contents("$project/app.php", <<<'PHP'
            <?php
            require getenv('SURFACE_AUTOLOAD');
            require __DIR__ . '/vendor/autoload.php';
            $info = Surface\Device\Device::info();
            Surface\App::run(new Surface\Text('result', 'Device: ' . $info['platform'] . '/' . $info['architecture']));
            PHP);
        $check('device', [...WINE_HOST, '--check', 'C:\Example\app.php'], ['Device: windows/x86_64'], $project, [
            'SURFACE_PLUGIN_DIR' => 'C:\Test\selected',
        ]);
        if ($portable) {
            file_put_contents("$project/.env.local", "SYNTHETIC=omit\n");
            if ($check(
                'build-device',
                [...WINE_SHELL, 'build', 'C:\Example', 'C:\Device', '--platform', 'windows'],
                ['Native app installed'],
                $sdk,
                ['SURFACE_FULL_RUNTIME' => '1'],
            )) {
                $examples['Device'] = ['Device: windows/x86_64', 'surface-app.exe', [$device]];
            }
        }
        $check('remove', [...$local, 'remove', 'device'], ['Local packages installed: 0'], $project);
        if ($portable && isset($report['libraries']['surface_plugin_secure_storage.dll'])) {
            copy(__DIR__ . '/runtime/secure-storage/app.php', "$project/app.php");
            $check('storage-install', [...$local, 'add', 'secure-storage'], ['Local packages installed: 1'], $project);
            if ($check(
                'build-storage',
                [...WINE_SHELL, 'build', 'C:\Example', 'C:\Storage'],
                ['Native app installed'],
                $sdk,
                ['SURFACE_APP_ID' => 'dev.surfacephp.teststorage'],
            )) {
                $examples['Storage'] = ['Storage result:', 'surface-core.exe', ['surface_plugin_secure_storage.dll']];
            }
        }
    }
    if (isset($args['example'])) {
        $examples['Additional'] = wineCustom($args, $drive, $report, $check);
    }
    if ($portable) {
        winePortable($drive, $examples, $report, $env, $check);
        ensure(
            count($examples)
            === (
                2
                + (int) isset($report['libraries']['surface_plugin_secure_storage.dll'])
                + (int) isset($args['example'])
            ),
            'Missing portable build',
        );
    }
}

function wineExercise(array $args, string $home, string $out, array &$env, array &$report): void
{
    $check = static function (
        string $name,
        array $command,
        array $expected = [],
        ?string $cwd = null,
        array $settings = [],
        int $timeout = 60,
        bool $reject = false,
    ) use ($home, $out, &$env, &$report): bool {
        $start = hrtime(true);
        $record = ['argv' => $command, 'cwd' => $cwd ?? $home, 'log' => "$name.log"];
        try {
            captureAcceptance($record, $out, $settings + $env, $timeout);
        } catch (RuntimeException $error) {
            if ($error instanceof AcceptanceInterrupted || !isset($record['interrupted'])) {
                throw $error;
            }
        }
        $text = file_get_contents("$out/$name.log");
        $exit = isset($record['interrupted']) ? null : $record['exit'];
        $ok =
            ($reject ? $exit > 0 : $exit === 0)
            && array_all($expected, fn($marker) => str_contains($text, $marker))
            && !str_contains($text, 'PHP Startup:')
            && !str_contains($text, 'Fatal error:');
        $status = $ok ? 'PASS' : 'FAIL';
        $report['commands'][$name] = compact('command', 'expected', 'exit', 'status')
        + [
            'expectFailure' => $reject,
            'logSha256' => $record['stdoutSha256'],
            'seconds' => round((hrtime(true) - $start) / 1e9, 2),
        ];
        writeJson("$out/results.json", $report);
        echo "$name $status $exit\n";
        return $ok;
    };
    ensure($check('boot', ['wineboot', '--init'], timeout: 90), 'Wine initialization failed');
    $drive = "$home/wine/drive_c";
    ensure(realpath($drive) === $drive, 'Expected private Wine drive');
    if (isset($args['redist'])) {
        $report['vcRuntime'] = wineRuntime($args['redist'], $drive, $env);
    }
    wineStage($args, $drive, $report);
    $folder = "$drive/Test";
    $env += [
        'SURFACE_APP_ID' => 'dev.surfacephp.testdll',
        'WINEPATH' => WINE_SDK,
        'SURFACE_DATA_DIR' => 'C:\Test\data',
        'SURFACE_WINE_TEST' => '1',
    ];
    $check('php', [...WINE_PHP, '-n', '-v'], ['PHP 8.5.12'], $folder);
    $expected = array_values(array_map(fn($hash) => " PASS $hash", $report['libraries']));
    $extension = [];
    if (isset($args['abi-extra'])) {
        copy($args['abi-extra'], "$folder/abi-extra.php");
        $report['abiExtra'] = hash_file('sha256', "$folder/abi-extra.php");
        $extension[] = 'C:\Test\abi-extra.php';
        $expected[] = 'Additional ABI checks passed';
    }
    $check(
        'abi',
        [
            ...WINE_PHP,
            '-n',
            '-d',
            'extension=C:\Test\php_ffi.dll',
            '-d',
            'ffi.enable=1',
            'C:\Test\windows-dll.php',
            'C:\Test\libraries',
            ...$extension,
        ],
        $expected,
        $folder,
        timeout: 180,
    );
    if (!isset($args['sdk'])) {
        return;
    }
    $sdk = "$drive/Surface SDK";
    $env += [
        'PHPRC' => WINE_SDK . '\php.ini',
        'SURFACE_PHP_EXTENSION_DIR' => WINE_SDK . '\ext',
        'SURFACE_AUTOLOAD' => WINE_SDK . '\sdk\autoload.php',
        'SURFACE_PLUGIN_DIR' => 'C:\Test\libraries',
    ];
    $check(
        'modules',
        [...WINE_PHP, '-m'],
        ['mbstring', 'fileinfo', 'intl', 'openssl', 'pdo_sqlite', 'sodium', 'zip'],
        $folder,
    );
    $check('composer', [...WINE_PHP, WINE_SDK . '\composer.phar', '--version'], ['Composer version 2.11.3'], $folder);
    $check(
        'version',
        [...WINE_SHELL, '--version'],
        ['SurfacePHP ' . trim(file_get_contents("$sdk/sdk-version"))],
        $sdk,
    );
    $check('help', [...WINE_SHELL, '--help'], ['plugin list'], $sdk);
    $check('nsh', [...WINE_HOST, '--nsh-api'], ['NavStack', 'pluginAbi', 'Screen.privacyShield'], $folder);
    copy(__DIR__ . '/runtime/app.php', "$folder/extensions.php");
    $check(
        'runtime',
        [...WINE_HOST, '--check', 'C:\Test\extensions.php'],
        ['Embedded PHP 8.5.12: SurfacePHP'],
        $folder,
    );
    $check('counter', [...WINE_HOST, '--check', WINE_SDK . '\templates\app.php'], ['Count: 2'], $folder);
    if (isset($args['release'])) {
        wineProjects($args, $drive, $report, $env, $check);
    }
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
interruptAcceptance();
[$php, $out] = array_splice($argv, 1, 2);
$assets = [];
for ($i = 1; $i < count($argv);) {
    if ($argv[$i] === '--assets') {
        $assets[] = array_splice($argv, $i, 2)[1];
    } else {
        ++$i;
    }
}
$args =
    options(['abi-extra', 'sdk', 'hosts', 'release', 'example', 'additional', 'redist'], ['release-assets', 'portable'])
    + compact('php', 'assets');
ensure(
    !isset($args[0])
    && is_dir($php)
    && ($assets || isset($args['release-assets']))
    && (!(isset($args['release-assets']) || isset($args['portable'])) || isset($args['sdk'], $args['release']))
    && (!isset($args['example']) || isset($args['portable']))
    && (!isset($args['additional']) || isset($args['example'])),
    'Supply Windows PHP, fresh report directory, DLL assets and matching SDK/release for portable builds',
);
mkdir($out, 0700, true);
$out = realpath($out);
$home = workspace('wine');
mkdir("$home/run", 0700);
$env = [
    'HOME' => $home,
    'PATH' => getenv('PATH'),
    'LANG' => 'C.UTF-8',
    'WINEPREFIX' => "$home/wine",
    'WINEDEBUG' => '-all,err+module,err+seh',
    'WINEDLLOVERRIDES' => 'mscoree,mshtml,winemenubuilder.exe=d',
    'XDG_DATA_HOME' => "$home/data",
    'XDG_CACHE_HOME' => "$home/cache",
    'XDG_CONFIG_HOME' => "$home/config",
    'XDG_RUNTIME_DIR' => "$home/run",
    'COMPOSER_DISABLE_NETWORK' => '1',
    'COMPOSER_ROOT_VERSION' => 'dev-main',
];
privateDisplay($home, $env, $out);
$report = [
    'host' => php_uname(),
    'level' => 'Wine compatibility layer',
    'commands' => [],
    'wine' => trim(testProcess(['wine', '--version'], 15, $home, $env)[1]),
    'runnerSha256' => hash_file('sha256', __FILE__),
    'abiTestSha256' => hash_file('sha256', __DIR__ . '/windows-dll.php'),
];
try {
    wineExercise($args, $home, $out, $env, $report);
    ensure(array_all($report['commands'], fn($case) => $case['status'] === 'PASS'), 'Wine checks failed');
    $report['status'] = 'PASS';
} catch (Throwable $error) {
    $report['status'] = 'FAIL';
    $report['reason'] = $error->getMessage();
    throw $error;
} finally {
    writeJson("$out/results.json", $report);
    if (is_dir("$home/wine")) {
        testProcess(['wineserver', '-k'], 15, $home, $env, false);
        testProcess(['wineserver', '-w'], 30, $home, $env, false);
    }
}
