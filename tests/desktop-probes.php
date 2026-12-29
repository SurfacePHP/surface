<?php

declare(strict_types=1);

require __DIR__ . '/process.php';
require __DIR__ . '/package-abi.php';

define('DESKTOP_OS', match (PHP_OS_FAMILY) {
    'Windows' => 'windows',
    'Darwin' => 'macos',
    'Linux' => 'linux',
});

function desktopCall(string $file, string $name): void
{
    $invoke = nativeLibrary($file, $name);
    $call = static function (string $op, array $args = []) use ($invoke) {
        for ($i = 0; $i < 400; ++$i) {
            $result = $invoke($op, json_encode((object) $args, JSON_THROW_ON_ERROR));
            ensure($result['ok'] === true, "Failed operation: $op");
            $value = $result['value'];
            if ($op === 'poll') {
                if ($value['done']) {
                    return $value['value'];
                }
                usleep(10000);
            } elseif (is_array($value) && isset($value['request'])) {
                $op = 'poll';
                $args = ['request' => $value['request']];
            } else {
                return $value;
            }
        }
        throw new RuntimeException("Timeout: $op");
    };
    switch ($name) {
        case 'battery':
            foreach (['status', 'unknown', 'status'] as $op) {
                $reply = $invoke($op, '[]');
                if ($op === 'unknown' || !$reply['ok']) {
                    abiError($reply);
                    ensure(
                        $op === 'unknown' || $reply['error'] === 'System battery unavailable',
                        'Unexpected battery error',
                    );
                    continue;
                }
                $value = $reply['value'];
                ensure(
                    is_int($value['percent'])
                    && $value['percent'] >= 0
                    && $value['percent'] <= 100
                    && array_key_exists('charging', $value)
                    && (is_bool($value['charging']) || $value['charging'] === null),
                    'Invalid battery status',
                );
            }
            break;
        case 'force_update':
            foreach ([18, 17] as $minimum) {
                $result = $call('check', compact('minimum'));
                ksort($result);
                ensure(
                    $result === ['installed' => 17, 'minimum' => $minimum, 'required' => $minimum > 17],
                    'Incorrect version check',
                );
            }
            break;
        case 'device':
            $info = $call('info');
            $arch = strtolower(php_uname('m'));
            $arch = ['amd64' => 'x86_64', 'arm64' => 'aarch64'][$arch] ?? $arch;
            ensure($info['platform'] === DESKTOP_OS && $info['architecture'] === $arch, 'Unexpected device');
            break;
        case 'background_tasks':
            ensure($call('schedule', ['id' => 7, 'delaySeconds' => 0])
            && $call('schedule', ['id' => 8, 'delaySeconds' => 120])
            && $call('cancel', ['id' => 8])
            && $call('drain') === [7]
            && $call('drain') === [], 'Incorrect queue lifecycle');
            break;
        case 'screenshots':
            ensure($call('isProtected') === false, 'Unexpected screenshot protection');
            break;
        case 'shortcuts':
            ensure($call('ids') === [], 'Unexpected shortcuts');
    }
    echo "$name ABI passed\n";
}

function desktopFile(string $name): string
{
    return match (DESKTOP_OS) {
        'windows' => "surface_plugin_$name.dll",
        'macos' => "libsurface_plugin_$name.dylib",
        'linux' => "libsurface_plugin_$name.so",
    };
}

function installedDesktop(string $libraries, string $report): void
{
    ensure(
        is_dir($libraries) && !is_link($libraries) && !file_exists($report) && !is_link($report),
        'Invalid probe paths',
    );
    $libraries = realpath($libraries);
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $cases = [];
    foreach ($pins->plugins as $slug => $_) {
        $manifest = ROOT . '/' . publicPluginPath($slug) . '/composer.json';
        $package = readJson($manifest);
        $meta = $package->extra->surfacephp ?? null;
        if (!isset($meta->plugin) || !in_array(DESKTOP_OS, $meta->desktopPlatforms ?? [DESKTOP_OS], true)) {
            continue;
        }
        ensure(
            $meta->plugin === str_replace('-', '_', $slug) && $package->name === "surfacephp/$slug",
            "Invalid plugin: $slug",
        );
        $file = desktopFile($meta->plugin);
        ensure(is_file("$libraries/$file") && !is_link("$libraries/$file"), "Missing library: $slug");
        $cases[$slug] = [
            'file' => $file,
            'sha256' => hash_file('sha256', "$libraries/$file"),
            'manifest' => hash_file('sha256', $manifest),
            'status' => 'NOT_RUN',
        ];
    }
    $actual = array_diff(scandir($libraries), ['.', '..']);
    ensure(
        count($cases) === 23 && count($actual) === 23 && !array_diff($actual, array_column($cases, 'file')),
        'Expected exactly 23 declared public libraries',
    );
    $result = [
        'host' => php_uname(),
        'machine' => php_uname('m'),
        'system' => DESKTOP_OS,
        'sdk' => $pins->sdk,
        'test' => hash_file('sha256', __FILE__),
        'abi' => hash_file('sha256', __DIR__ . '/package-abi.php'),
        'command' => $_SERVER['argv'],
        'level' => 'runtime/ABI',
        'status' => 'FAIL',
    ];
    $temp = temporary(sys_get_temp_dir(), 'desktop-');
    try {
        writeJson("$temp/force-update.json", ['build' => '17']);
        $env = array_replace(getenv(), [
            'SURFACE_DATA_DIR' => $temp,
            'SURFACE_PLUGIN_DIR' => $temp,
            'SURFACE_APP_ID' => 'dev.surfacephp.probe',
        ]);
        $objc = [];
        if (DESKTOP_OS === 'macos') {
            $details = preg_replace('/\.json$/D', '', $report) . '.objc.json';
            testProcess(
                [
                    PHP_BINARY,
                    __DIR__ . '/macos-probes.php',
                    '--plugins',
                    ROOT . '/plugins',
                    '--libraries',
                    $libraries,
                    '--report',
                    $details,
                ],
                600,
                env: $env,
            );
            $objc = (array) readJson($details)->cases;
            ensure(count($objc) === 11 && !array_diff_key($objc, $cases), 'Incomplete Objective-C probes');
            $result['objc'] = hash_file('sha256', $details);
        }
        foreach ($cases as $slug => &$case) {
            $path = "$libraries/" . $case['file'];
            try {
                if (isset($objc[$slug])) {
                    ensure(
                        $objc[$slug]->status === 'PASS' && $objc[$slug]->librarySha256 === $case['sha256'],
                        "Different library: $slug",
                    );
                    $case['observations'] = $objc[$slug]->observations;
                } else {
                    foreach (['package-abi.php', 'desktop-probes.php'] as $script) {
                        testProcess(
                            abiCommand(__DIR__ . "/$script", $path, str_replace('-', '_', $slug)),
                            30,
                            env: $env,
                        );
                    }
                }
                ensure(hash_file('sha256', $path) === $case['sha256'], "Library changed: $slug");
                $case['status'] = 'PASS';
            } catch (Throwable $error) {
                $case['status'] = 'FAIL';
                $case['reason'] = $error->getMessage();
                fwrite(STDERR, "$slug: {$case['reason']}\n");
            }
        }
        unset($case);
        ensure(array_all($cases, fn($row) => $row['status'] === 'PASS'), 'Desktop ABI probes failed');
        $result['status'] = 'PASS';
    } finally {
        removeTree($temp);
        testReport($report, $result + compact('cases'));
    }
    echo DESKTOP_OS, ' 23 libraries verified; report SHA-256: ', hash_file('sha256', $report), "\n";
}

function historicalDesktop(): void
{
    $temp = temporary(sys_get_temp_dir(), 'desktop-');
    $target = "$temp/target";
    $failed = [];
    try {
        directory($target);
        if (DESKTOP_OS === 'macos') {
            run([
                'clang',
                '-fobjc-arc',
                '-fblocks',
                '-framework',
                'Foundation',
                __DIR__ . '/desktop-worker.m',
                '-o',
                "$target/worker",
            ]);
        }
        putenv("CARGO_TARGET_DIR=$target");
        putenv("SURFACE_DATA_DIR=$temp");
        putenv('SURFACE_APP_ID=dev.surfacephp.probe');
        foreach (file(__DIR__ . '/desktop-plugins.lock', FILE_IGNORE_NEW_LINES) as $line) {
            [$slug, $rev] = preg_split('/\s+/', $line);
            ensure(
                preg_match('/^[a-z0-9-]+$/D', $slug) && preg_match('/^[a-f0-9]{40}$/D', $rev),
                'Invalid historical pin',
            );
            if (DESKTOP_OS === 'linux' && $slug === 'permissions') {
                continue;
            }
            echo "::group::$slug\n";
            try {
                $folder = "$temp/$slug";
                $name = str_replace('-', '_', $slug);
                $src = "$folder/native/" . DESKTOP_OS;
                run(['git', 'init', '-q', $folder]);
                run([
                    'git',
                    '-C',
                    $folder,
                    'fetch',
                    '-q',
                    '--depth=1',
                    "https://github.com/SurfacePHP/$slug.git",
                    $rev,
                ]);
                run(['git', '-C', $folder, 'checkout', '-q', '--detach', $rev]);
                if (DESKTOP_OS === 'macos') {
                    run([
                        'xcrun',
                        '--sdk',
                        'iphonesimulator',
                        'clang',
                        '-fobjc-arc',
                        '-fblocks',
                        '-target',
                        'arm64-apple-ios17.0-simulator',
                        '-fsyntax-only',
                        '-I',
                        ROOT . '/platform/apple/plugins',
                        "$folder/native/apple-mobile/Plugin.m",
                    ]);
                }
                if (is_file("$src/Cargo.toml")) {
                    foreach (['test', 'build'] as $action) {
                        run(['cargo', $action, '--locked', '--quiet', '--manifest-path', "$src/Cargo.toml"]);
                    }
                    $path = "$target/debug/" . desktopFile($name);
                } else {
                    $path = "$target/" . desktopFile($name);
                    run(['bash', "$src/build.sh", $path]);
                }
                run(abiCommand(__FILE__, $path, $name));
                if (DESKTOP_OS === 'macos' && in_array($name, ['camera', 'location', 'share', 'biometrics'], true)) {
                    run(["$target/worker", $path, $name]);
                }
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage() . "\n");
                $failed[] = $slug;
            }
            echo "::endgroup::\n";
        }
    } finally {
        removeTree($temp);
    }
    ensure(!$failed, 'Failed: ' . implode(', ', $failed));
}

if ($argc === 1) {
    historicalDesktop();
} elseif ($argc === 3 && !str_starts_with($argv[1], '-')) {
    desktopCall($argv[1], $argv[2]);
} else {
    $args = options(['libraries', 'report']);
    installedDesktop($args['libraries'], $args['report']);
}
