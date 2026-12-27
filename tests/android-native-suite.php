<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/android-libraries.php';
require_once __DIR__ . '/support.php';

const SUITE_SERIAL = 'emulator-5560';

const SUITE_PORT = '5038';

const APK_OPTIONS = ['--serial', SUITE_SERIAL, '--port', SUITE_PORT, '--apk', '{apk}'];

const NATIVE_CASES = [
    'counter' => ['counter', 'gui', [...APK_OPTIONS, '--lifecycle']],
    'device' => ['device', 'device', APK_OPTIONS],
    'native' => ['native', 'native', APK_OPTIONS],
    'todo' => ['todo', 'todo', [...APK_OPTIONS, '--package', '{app}', '--reset-data']],
    'accessibility' => ['window', 'accessibility', [SUITE_SERIAL, SUITE_PORT, '{apk}']],
    'window' => ['window', 'adaptive', [SUITE_PORT, SUITE_SERIAL, '{apk}', 'window']],
    'adaptive' => ['adaptive', 'adaptive', [SUITE_PORT, SUITE_SERIAL, '{apk}', 'adaptive']],
    'plugins' => ['plugins', 'device', [...APK_OPTIONS, '--package', '{app}']],
    'go' => ['go', 'go', APK_OPTIONS],
    'intents' => ['intents', 'intents', [SUITE_SERIAL, SUITE_PORT, '{apk}']],
    'features' => ['features', 'features', ['{apk}', '{provider}']],
    'actions' => ['actions', 'actions', ['{apk}', '{provider}']],
    'scan' => ['actions', 'actions', ['{apk}', '{provider}', 'scan']],
    'providers' => ['intents', 'providers', ['{apk}', '{provider}']],
    'checks' => ['checks', 'checks', ['{apk}', '{provider}']],
    'extensions' => ['extensions', 'extensions', ['{apk}', '{provider}']],
    'storage' => ['storage', 'storage', ['{apk}']],
    'admob' => ['admob', 'operations', ['{apk}', 'admob']],
    'biometrics' => ['biometrics', 'operations', ['{apk}', 'biometrics']],
    'third' => ['third', 'third-party', APK_OPTIONS],
];

function suiteAdb(string ...$args): string
{
    return testProcess(['adb', '-P', SUITE_PORT, '-s', SUITE_SERIAL, ...$args], 40)[1];
}

function privateEmulator(): void
{
    ensure(
        getenv('ANDROID_SERIAL') === SUITE_SERIAL
        && getenv('ADB_SERVER_PORT') === SUITE_PORT
        && getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
        && getenv('SURFACE_ANDROID_TEST_WORK')
        && trim(suiteAdb('shell', 'getprop', 'ro.kernel.qemu')) === '1',
        'Use an isolated disposable emulator',
    );
    foreach (['wifi', 'data'] as $kind) {
        suiteAdb('shell', 'svc', $kind, 'disable');
    }
}

function suiteLog(array $cmd, array $env, string $file, int $seconds): int
{
    // Child processes can reopen stdout. Append to preserve their earlier observations.
    $log = fopen($file, 'ab');
    $process = proc_open($cmd, [['file', '/dev/null', 'r'], $log, $log], $pipes, null, $env + getenv());
    try {
        $end = hrtime(true) + ($seconds * 1e9);
        while (($status = proc_get_status($process))['running']) {
            ensure(hrtime(true) < $end, 'Timed out');
            usleep(50000);
        }
        return $status['exitcode'];
    } finally {
        stopTest($process);
        fclose($log);
    }
}

function nativeCase(string $case, string $apps, object $builds, string $dir, ?string $provider): array
{
    [$profile, $script, $arguments] = NATIVE_CASES[$case];
    $build = $builds->$profile;
    $app = $build->id;
    $apk = "$apps/$profile.apk";
    ensure(
        $build->status === 'PASS'
        && hash_file('sha256', $apk) === $build->apkSha256
        && preg_match('/^dev\.surfacephp\.[a-z0-9.]+$/D', $app),
        "Invalid app or hash: $profile",
    );
    $runner = __DIR__ . "/android-$script.php";
    $command = [
        PHP_BINARY,
        $runner,
        ...str_replace(['{apk}', '{app}', '{provider}'], [$apk, $app, $provider ?? ''], $arguments),
    ];
    suiteAdb('logcat', '-c');
    $start = hrtime(true);
    try {
        $exit = suiteLog(
            $command,
            ['SURFACE_ANDROID_TEST_ARTIFACTS' => $dir],
            "$dir/test.log",
            ['admob' => 390, 'actions' => 425][$profile] ?? 300,
        );
        $crashes = suiteAdb('logcat', '-b', 'crash', '-d');
        file_put_contents("$dir/crashes.txt", $crashes);
        $pass = $exit === 0 && !str_contains($crashes, $app);
        $installed = [];
        if ($pass) {
            $installed = verifyInstalledVersion(suiteAdb('shell', 'dumpsys', 'package', $app), $build);
        } else {
            if ($case === 'features' && is_file("$dir/observations.json")) {
                $failed = array_filter(
                    (array) readJson("$dir/observations.json"),
                    fn($item) => $item->status === 'FAIL',
                );
                echo 'Failed NSH sections: ', implode(', ', array_keys($failed)), "\n";
            }
            file_put_contents("$dir/failure.png", suiteAdb('exec-out', 'screencap', '-p'));
        }
        return (
            $installed
            + compact('command', 'exit')
            + [
                'status' => $pass ? 'PASS' : 'FAIL',
                'seconds' => round((hrtime(true) - $start) / 1e9, 2),
                'apkSha256' => $build->apkSha256,
                'testSha256' => hash_file('sha256', $runner),
                'logSha256' => hash_file('sha256', "$dir/test.log"),
            ]
        );
    } finally {
        foreach (in_array('{provider}', $arguments, true) ? [$app, 'dev.surfacephp.fixture'] : [$app] as $package) {
            suiteAdb('shell', 'am', 'force-stop', $package);
            if (in_array(
                "package:$package",
                preg_split('/\R/', suiteAdb('shell', 'pm', 'list', 'packages', $package)),
                true,
            )) {
                suiteAdb('uninstall', $package);
            }
        }
    }
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    $apps = realpath($argv[1]);
    $out = $argv[2];
    $provider = null;
    $cases = [];
    for ($i = 3; $i < $argc; $i += 2) {
        $value = $argv[$i + 1];
        if ($argv[$i] === '--provider' && $provider === null) {
            ensure(is_file($value), 'Missing provider');
            $provider = realpath($value);
        } else {
            ensure(
                $argv[$i] === '--case' && isset(NATIVE_CASES[$value]) && !in_array($value, $cases, true),
                'Invalid case',
            );
            $cases[] = $value;
        }
    }
    $cases = $cases ?: array_diff(array_keys(NATIVE_CASES), ['third', 'scan']);
    ensure(
        !in_array('scan', $cases, true) || is_file((string) getenv('SURFACE_ANDROID_CAMERA_IMAGE')),
        'Supply QR camera image',
    );
    ensure(!in_array('go', $cases, true) || is_file((string) getenv('SURFACE_SDK')), 'Supply SURFACE_SDK');
    ensure(
        $provider || !array_any($cases, fn($k) => in_array('{provider}', NATIVE_CASES[$k][2], true)),
        'Supply --provider',
    );
    ensure($apps && !file_exists($out) && !is_link($out) && mkdir($out, 0700, true), 'Use a new evidence directory');
    $builds = readJson("$apps/results.json");
    privateEmulator();
    $report = [
        'host' => php_uname(),
        'device' => trim(suiteAdb('shell', 'getprop', 'ro.build.fingerprint')),
        'providerSha256' => $provider ? hash_file('sha256', $provider) : null,
    ];
    foreach ([
        'extensions' => ['extensionFilter', 'SURFACE_ANDROID_EXTENSION_CASE'],
        'actions' => ['actionsFilter', 'SURFACE_ANDROID_ACTIONS'],
    ] as $case => [$key, $var]) {
        if (in_array($case, $cases, true) && getenv($var)) {
            $report[$key] = getenv($var);
        }
    }
    foreach ($cases as $case) {
        mkdir("$out/$case", 0700);
        try {
            $row = nativeCase($case, $apps, $builds, "$out/$case", $provider);
        } catch (Throwable $error) {
            $row = ['status' => 'FAIL', 'error' => $error->getMessage()];
        }
        $report['cases'][$case] = $row;
        writeJson("$out/results.json", $report);
        echo "$case ", json_encode($row, JSON_THROW_ON_ERROR), "\n";
    }
    exit((int) array_any($report['cases'], fn($row) => $row['status'] !== 'PASS'));
}
