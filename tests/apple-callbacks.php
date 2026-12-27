<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

const APPLE_MOCKS = __DIR__ . '/apple-mocks';

function callbackHeaders(string $folder): object
{
    $headers = [];
    foreach (filesIn($folder) as $name => $file) {
        if (str_ends_with($name, '.h')) {
            $headers[$name] = hash_file('sha256', $file);
        }
    }
    ksort($headers);
    return (object) $headers;
}

function callbackFlags(array $args, array &$env): array
{
    if (PHP_OS_FAMILY === 'Darwin') {
        return ['-framework', 'Foundation'];
    }
    $prefix = isset($args['prefix']) ? realpath($args['prefix']) : false;
    ensure(
        $prefix && is_file("$prefix/lib/libgnustep-base.so"),
        'Run tests/build-objc-mocks.php and supply --prefix WORK/prefix',
    );
    $env += ['LD_LIBRARY_PATH' => "$prefix/lib", 'GNUSTEP_CONFIG_FILE' => "$prefix/etc/GNUstep.conf"];
    $ld = testProcess(['sh', '-c', 'command -v ld.lld'], 5, env: $env, check: false)[0] === 0 ? 'lld' : 'gold';
    return [
        '-fobjc-runtime=gnustep-2.0',
        '-fconstant-string-class=NSConstantString',
        '-fobjc-exceptions',
        '-fexceptions',
        '-pthread',
        '-DGNUSTEP=1',
        '-isystem',
        "$prefix/include",
        "-fuse-ld=$ld",
        "-L$prefix/lib",
        '-lgnustep-base',
        '-lobjc',
        '-lm',
    ];
}

function callbackSuite(
    string $work,
    array $args,
    array $suites,
    string $folder,
    string $tests,
    string $target,
    array &$report,
): void {
    $env = [
        'PATH' => getenv('PATH'),
        'HOME' => $work,
        'TMPDIR' => $work,
        'LANG' => 'C.UTF-8',
        'MAGICK_THREAD_LIMIT' => '1',
    ];
    $flags = callbackFlags($args, $env);
    $desktop = $target === 'macos';
    $bridge = isset($args['bridge']);
    $plugins = realpath($args['plugins'] ?? ROOT . '/plugins');
    ensure($bridge || $plugins, 'Missing plugin directory');
    if (PHP_OS_FAMILY !== 'Darwin') {
        file_put_contents(
            "$work/TargetConditionals.h",
            sprintf(
                "#define TARGET_OS_IOS %d\n#define TARGET_OS_OSX %d\n#define TARGET_OS_SIMULATOR 0\n",
                !$desktop,
                $desktop,
            ),
        );
    }
    if ($desktop) {
        $flags[] = '-DSURFACE_TEST_MACOS=1';
    }
    foreach ($suites as $name) {
        $source = $bridge
            ? realpath(ROOT . '/platform/apple/plugins/SurfaceApplePlugin.m')
            : "$plugins/$name/native/" . ($desktop ? 'macos/plugin.m' : 'apple-mobile/Plugin.m');
        $suite = "$folder/$name.m";
        $item = ['status' => 'FAIL'];
        try {
            $item['source'] = hash_file('sha256', $source);
            $item['suite'] = hash_file('sha256', $suite);
            $parent = dirname($source, 2);
            $includes = [];
            foreach ([dirname($source), $parent] as $base) {
                foreach (glob("$base/*.h") as $file) {
                    $includes[substr($file, strlen($parent) + 1)] = hash_file('sha256', $file);
                }
            }
            $item['includes'] = (object) $includes;
            if ($desktop && is_file("$tests/$name.m")) {
                $item['mobileSuite'] = hash_file('sha256', "$tests/$name.m");
            }
            echo "$name {$item['source']}\n";
            $defines = $name === 'files' ? ['-DSURFACE_TEST_DOCUMENTS=1'] : [];
            if (is_file("$tests/$name.h")) {
                $defines[] = "-DTEST_SETUP=\"$tests/$name.h\"";
            }
            $text = file_get_contents($source);
            $libraries = str_contains($text, '<sqlite3.h>') ? ['-lsqlite3'] : [];
            if ($bridge) {
                $defines[] = '-DSURFACE_TEST_BRIDGE=1';
            }
            if (in_array(
                $name,
                [
                    'qr-scanner',
                    'share',
                    'device',
                    'shortcuts',
                    'text-to-speech',
                    'native-maps',
                    'screenshots',
                    'admob',
                    'camera',
                ],
                true,
            )) {
                $defines[] = '-DSURFACE_TEST_' . strtoupper(str_replace('-', '_', $name)) . '=1';
            }
            if ($desktop && str_contains($text, 'surface_plugin_shutdown(')) {
                $defines[] = '-DSURFACE_TEST_SHUTDOWN=1';
            }
            $sizes = match ($name) {
                'camera' => ['640x320', '1024x512', '2048x1024'],
                'screenshots' => ['360x760'],
                default => [],
            };
            foreach ($sizes as $size) {
                $format = $name === 'camera' ? 'JPEG' : 'PNG';
                $path = $work . '/' . ($name === 'camera' ? $size : 'capture') . '.fixture';
                testProcess(
                    ['magick', '-size', $size, 'gradient:black-white', '-strip', "$format:$path"],
                    10,
                    $work,
                    $env,
                );
                ensure(
                    testProcess(['magick', $path, '-format', '%m %wx%h', 'info:'], 10, $work, $env)[1]
                    === "$format $size",
                    'Unexpected image fixture format',
                );
                $item['fixtures'][$name === 'camera' ? $size : basename($path)] = hash_file('sha256', $path);
            }
            $binary = "$work/$name";
            testProcess(
                [
                    'clang',
                    '-fobjc-arc',
                    '-fblocks',
                    '-Wall',
                    '-Wextra',
                    '-Wno-unused-parameter',
                    ...$defines,
                    '-Werror=implicit-function-declaration',
                    '-Werror=return-type',
                    '-g',
                    '-O1',
                    '-I',
                    $work,
                    '-I',
                    $tests,
                    '-I',
                    APPLE_MOCKS,
                    '-I',
                    ROOT . '/platform/apple/plugins',
                    "-DPLUGIN_SOURCE=\"$source\"",
                    "-DTEST_SOURCE=\"$suite\"",
                    APPLE_MOCKS . '/main.m',
                    ...$flags,
                    ...$libraries,
                    '-o',
                    $binary,
                ],
                60,
                $work,
                $env,
            );
            $item['output'] = '';
            foreach ($name === 'background-tasks' ? ['default', 'registration-denied'] : ['default'] as $variant) {
                [$code, $out, $err] = testProcess(
                    [$binary],
                    25,
                    $work,
                    ['SURFACE_TEST_VARIANT' => $variant] + $env,
                    false,
                );
                $item['output'] .= $out . $err;
                $item['exit'] = $code;
                echo $out, $err;
                ensure(
                    $code === 0 && preg_match('/^PASS [1-9]\d* calls, [1-9]\d* assertions$/m', $out . $err),
                    "Missing successful callback results: $variant",
                );
            }
            $item['status'] = 'PASS';
        } catch (RuntimeException $error) {
            $item['error'] = $error->getMessage();
            fwrite(STDERR, "$name {$item['error']}\n");
        }
        $report['cases'][$name] = $item;
    }
}

umask(0077);
$command = $argv;
$packages = [];
for ($i = 1; $i < count($argv);) {
    if ($argv[$i] === '--package') {
        $packages[] = array_splice($argv, $i, 2)[1];
    } else {
        ++$i;
    }
}
$args = options(['prefix', 'target', 'plugins', 'tests', 'report'], ['bridge']);
$target = $args['target'] ?? 'ios';
ensure(
    !isset($args[0])
    && in_array($target, ['ios', 'macos'], true)
    && (!isset($args['bridge']) || $target === 'ios' && !$packages),
    'Choose iOS, macOS or separate iOS bridge checks',
);
ensure(!isset($args['report']) || !is_link($args['report']) && !file_exists($args['report']), 'Choose a fresh report');
$tests = realpath($args['tests'] ?? APPLE_MOCKS);
ensure($tests !== false, 'Missing test directory');
$folder = isset($args['bridge']) ? APPLE_MOCKS . '/core' : $tests . ($target === 'macos' ? '/macos' : '');
$suites = array_unique(
    $packages ?: array_diff(array_map(fn($path) => basename($path, '.m'), glob("$folder/*.m")), ['main']),
);
sort($suites);
ensure(
    $suites && array_all($suites, fn($name) => preg_match('/^[a-z][a-z0-9-]+$/D', $name)),
    'Invalid Objective-C suite',
);
$report = compact('command', 'target')
+ [
    'level' => 'unit/mock',
    'host' => php_uname(),
    'cases' => [],
    'compiler' => explode("\n", testProcess(['clang', '--version'], 15)[1])[0],
    'runner' => hash_file('sha256', __FILE__),
    'bridge' => hash_file('sha256', ROOT . '/platform/apple/plugins/SurfaceApplePlugin.h'),
    'harness' => hash_file('sha256', APPLE_MOCKS . '/main.m'),
    'headers' => callbackHeaders(APPLE_MOCKS),
];
if ($tests !== APPLE_MOCKS) {
    $report['testHeaders'] = callbackHeaders($tests);
}
echo $report['compiler'], "\n";
$work = temporary(sys_get_temp_dir(), 'surface-objc-');
try {
    callbackSuite($work, $args, $suites, $folder, $tests, $target, $report);
} finally {
    removeTree($work);
}
if (isset($args['report'])) {
    testReport($args['report'], $report);
}
exit((int) in_array('FAIL', array_column($report['cases'], 'status'), true));
