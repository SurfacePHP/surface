<?php

declare(strict_types=1);

require_once __DIR__ . '/android-native-suite.php';
require_once __DIR__ . '/build-qr.php';

const PAIRING_CLIENTS = [
    'go' => 'dev.surfacephp.go',
    'dev' => 'dev.surfacephp.client',
    'custom' => 'dev.surfacephp.custom',
];

const PAIRING_METHODS = ['qr', 'manual', 'protocol'];

function pairingCamera($stream, string $work): void
{
    stream_set_timeout($stream, 15);
    ensure(
        trim((string) fgets($stream)) === 'Surface Go: http://127.0.0.1:8765'
        && preg_match('/^Pairing token: ([a-zA-Z0-9_-]{43})$/D', trim((string) fgets($stream)), $match),
        'Expected an unused port 8765 and a working surface dev',
    );
    file_put_contents("$work/token", $match[1]);
    $uri = 'surfacego://connect?' . http_build_query(['server' => 'http://127.0.0.1:8765', 'token' => $match[1]]);
    $rows = [];
    while (true) {
        $line = fgets($stream, 4096);
        ensure($line !== false, 'Missing terminal QR code');
        $line = preg_replace('/\x1b\[[0-9;]+m/', '', rtrim($line, "\r\n"));
        if (str_starts_with($line, 'Android USB:')) {
            break;
        }
        ensure(
            count($rows) < 256 && preg_match('/^[█▄▀ ]{1,256}$/uD', $line),
            'Expected ANSIUTF8 pairing code from qrencode',
        );
        foreach (['█▀', '█▄'] as $white) {
            $row = '';
            foreach (preg_split('//u', $line, flags: PREG_SPLIT_NO_EMPTY) as $pixel) {
                $row .= str_contains($white, $pixel) ? "\xff" : "\0";
            }
            ensure(!$rows || strlen($row) === strlen($rows[0]), 'Uneven QR rows');
            $rows[] = $row;
        }
    }
    ensure($rows !== [], 'Empty QR code');
    file_put_contents(
        "$work/code.pgm",
        'P5' . "\n" . strlen($rows[0]) . ' ' . count($rows) . "\n255\n" . implode('', $rows),
    );
    cameraFrame("$work/code.pgm", "$work/camera.png", $uri, ['-sample', '500%']);
}

function pairingPreview(string $sdk, string $work, ?string $source, string $entry, Closure $action): int
{
    $project = "$work/preview";
    mkdir($project, 0700);
    mkdir("$work/home", 0700);
    if ($source) {
        copyTree("$source/vendor", "$project/vendor");
        copy("$source/composer.json", "$project/composer.json");
    }
    copy($entry, "$project/app.php");
    $env = ['HOME' => "$work/home", 'PATH' => getenv('PATH'), 'TMPDIR' => $work, 'LANG' => 'C.UTF-8'];
    $server = proc_open(
        [$sdk, 'dev', $project, '--port', '8765'],
        [
            ['file', '/dev/null',        'r'],
            ['pipe', 'w'],
            ['file', "$work/server.log", 'ab'],
        ],
        $pipes,
        "$work/home",
        $env,
    );
    try {
        pairingCamera($pipes[1], $work);
        $wrong = proc_open(
            [PHP_BINARY, __FILE__, '--upgrade-server'],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR],
            $control,
            $work,
            $env,
        );
        try {
            stream_set_timeout($control[1], 10);
            $port = trim((string) fgets($control[1]));
            ensure(
                ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535,
                'Protocol test server failed to start',
            );
            return $action([
                'SURFACE_PAIRING_WORK' => $work,
                'SURFACE_ANDROID_CAMERA_IMAGE' => "$work/camera.png",
                'SURFACE_PROTOCOL_TEST_PORT' => $port,
                'SURFACE_PREVIEW_PID' => (string) proc_get_status($server)['pid'],
            ]);
        } finally {
            // stopTest calls proc_close, which also closes the process pipes.
            stopTest($wrong);
        }
    } finally {
        stopTest($server);
    }
}

function pairingDiagnostics(string $temp, string $folder, string $project): void
{
    $log = suiteAdb('logcat', '-d', '-s', 'CameraService', 'Camera', 'SurfacePHP', 'AndroidRuntime');
    $facts = [
        'cameraEvents' => substr_count($log, 'Camera'),
        'errorEvents' => substr_count($log, ' E '),
        'workerStarted' => is_file("$project/worker.tmp"),
        'frames' => [],
    ];
    $phrases = [
        'scan a qr',
        'cancel',
        'camera',
        'unavailable',
        'manually',
        'connected',
        'failed',
        'confirm',
        'pairing',
        'expired',
        'worker',
        'rebuild',
        'count',
        'missing',
        'android',
        'cannot',
        'code',
        'update',
        'protocol',
        'connect',
        'token',
        'ready',
        'counter',
    ];
    foreach (glob("$temp/*.png") as $shot) {
        $ocr = strtolower(testProcess(['tesseract', $shot, 'stdout', '--psm', '11'], 20, check: false)[1]);
        $stats = output([
            'magick',
            $shot,
            '-gravity',
            'center',
            '-crop',
            '640x640+0+0',
            '-format',
            '%[fx:mean] %[fx:standard_deviation]',
            'info:',
        ]);
        $facts['frames'][basename($shot, '.png')] = [
            'labels' => array_values(array_filter($phrases, fn($p) => str_contains($ocr, $p))),
            'meanAndDeviation' => $stats,
        ];
    }
    writeJson("$folder/diagnostic.json", $facts);
}

function pairingCase(string $case, string $method, string $folder, string $apk, object $build, string $entry): array
{
    $work = getenv('SURFACE_PAIRING_WORK');
    $project = "$work/preview";
    $temp = "$work/$case";
    mkdir($temp, 0700);
    mkdir($folder, 0700);
    foreach (['restart.tmp', 'worker.tmp'] as $file) {
        if (file_exists("$project/$file")) {
            unlink("$project/$file");
        }
    }
    file_put_contents("$project/app.php", str_replace('pairing-count', $case, file_get_contents($entry)));
    suiteAdb('logcat', '-c');
    $start = hrtime(true);
    try {
        $cmd = [
            PHP_BINARY,
            __DIR__ . '/android-pairing.php',
            '--serial',
            SUITE_SERIAL,
            '--port',
            SUITE_PORT,
            '--apk',
            $apk,
            '--package',
            $build->id,
            '--reset-data',
        ];
        $exit = suiteLog(
            $cmd,
            ['SURFACE_ANDROID_TEST_ARTIFACTS' => $temp, 'SURFACE_PAIRING_METHOD' => $method],
            "$temp/test.log",
            200,
        );
        $log = file_get_contents("$temp/test.log");
        file_put_contents("$folder/test.log", str_replace(file_get_contents("$work/token"), '[redacted]', $log));
        $crash = str_contains(suiteAdb('logcat', '-b', 'crash', '-d'), $build->id);
        $passed = $exit === 0 && !$crash;
        $version = $passed ? verifyInstalledVersion(suiteAdb('shell', 'dumpsys', 'package', $build->id), $build) : [];
        // Never retain frames of the scanner, token field or confirmation form.
        foreach ([
            'initial',
            'connected',
            'incremented',
            'updated',
            'offline',
            'restored',
            'restarted',
            'diagnostic',
            'returned',
            'mismatch',
            'pong',
            'denied',
            'retried',
        ] as $key) {
            if (is_file("$temp/$key.png") && ($passed || $key === 'initial')) {
                copy("$temp/$key.png", "$folder/$key.png");
            }
        }
        if ($exit !== 0) {
            pairingDiagnostics($temp, $folder, $project);
        }
        return (
            $version
            + compact('exit', 'crash')
            + [
                'status' => $passed ? 'PASS' : 'FAIL',
                'seconds' => round((hrtime(true) - $start) / 1e9, 2),
                'apkSha256' => $build->apkSha256,
                'logSha256' => hash_file('sha256', "$folder/test.log"),
            ]
        );
    } finally {
        suiteAdb('shell', 'am', 'force-stop', $build->id);
        suiteAdb('reverse', '--remove-all');
    }
}

function installedPairing(
    string $sdk,
    string $apps,
    string $out,
    string $manifest,
    string $entry,
    array $clients,
    array $methods,
): int {
    privateEmulator();
    ensure(is_file(getenv('SURFACE_PAIRING_WORK') . '/token'), 'Missing preview host');
    $builds = readJson($manifest);
    $report = [
        'host' => php_uname(),
        'device' => trim(suiteAdb('shell', 'getprop', 'ro.build.fingerprint')),
        'sdk' => trim(file_get_contents(dirname($sdk) . '/sdk-version')),
        'sdkSha256' => hash_file('sha256', $sdk),
        'serverSha256' => hash_file('sha256', dirname($sdk) . '/preview-server.php'),
        'testSha256' => hash_file('sha256', __DIR__ . '/android-pairing.php'),
        'projectSha256' => hash_file('sha256', $entry),
        'manifestSha256' => hash_file('sha256', $manifest),
        'cases' => [],
    ];
    mkdir($out, 0700, true);
    foreach ($clients as $name) {
        $apk = "$apps/$name.apk";
        $build = $builds->$name;
        ensure(
            $build->status === 'PASS'
            && $build->id === (PAIRING_CLIENTS[$name] ?? 'dev.surfacephp.external')
            && hash_file('sha256', $apk) === $build->apkSha256,
            "Unverified client: $name",
        );
        foreach ($methods as $method) {
            $case = "$name-$method";
            echo "Testing $case\n";
            try {
                $row = pairingCase($case, $method, "$out/$case", $apk, $build, $entry);
            } catch (Throwable $error) {
                $row = ['status' => 'FAIL', 'error' => $error->getMessage()];
            }
            $report['cases'][$case] = $row;
            writeJson("$out/results.json", $report);
            echo "$case {$row['status']}\n";
        }
    }
    return (int) array_any($report['cases'], fn($row) => $row['status'] !== 'PASS');
}

function pairedResults(?Closure $device, Closure $pairing): int
{
    $status = $device ? $device() : 0;
    $paired = $pairing();
    return (int) ($status !== 0 || $paired !== 0);
}

function pairingSuite(array $argv): int
{
    umask(0077);
    $sdk = realpath($argv[1]);
    $apps = realpath($argv[2]);
    $out = $argv[3];
    $clients = $methods = [];
    $device = null;
    $inside = false;
    for ($i = 4; $i < count($argv); ++$i) {
        switch ($argv[$i]) {
            case '--client':
                $clients[] = $argv[++$i];
                break;
            case '--method':
                $methods[] = $argv[++$i];
                break;
            case '--device-report':
                $device = $argv[++$i];
                break;
            case '--inside':
                $inside = true;
                break;
            default:
                throw new RuntimeException("Unknown option: $argv[$i]");
        }
    }
    ensure(
        $sdk && $apps && is_file(dirname($sdk) . '/sdk-version') && !file_exists($out) && !is_link($out),
        'Provide installed SDK and fresh evidence path',
    );
    $manifest = is_file("$apps/results.json") ? "$apps/results.json" : "$apps/manifest.json";
    ensure(
        is_file($manifest)
        && !array_diff($clients, [...array_keys(PAIRING_CLIENTS), 'third-dev'])
        && !array_diff($methods, PAIRING_METHODS)
        && $clients === array_unique($clients)
        && $methods === array_unique($methods),
        'Missing manifest or invalid selection',
    );
    $source = null;
    $entry = __DIR__ . '/runtime/pairing/app.php';
    if (in_array('third-dev', $clients, true)) {
        ensure($clients === ['third-dev'] && $methods === ['manual'], 'Test third-dev separately with manual pairing');
        $source = "$apps/Проект third party";
        $build = readJson("$apps/build.json");
        $entry = __DIR__ . '/runtime/third-party/app.php';
        ensure(
            hash_file('sha256', "$source/vendor/acme/demo-echo/src/DemoEcho.php") === $build->apiSha256
            && hash_file('sha256', $entry) === $build->fixtureSha256,
            'Rebuild third-party fixture',
        );
    }
    if ($device !== null) {
        ensure(
            !$clients
            && !$methods
            && !file_exists($device)
            && !is_link($device)
            && (realpath(dirname($device)) !== realpath(dirname($out)) || basename($device) !== basename($out))
            && is_file("$apps/device.apk")
            && basename($manifest) === 'results.json',
            'Use a fresh separate Device report and all launchers',
        );
    }
    if ($inside) {
        return pairedResults(
            $device === null
                ? null
                : fn() => testProcess(
                    [PHP_BINARY, __DIR__ . '/android-native-suite.php', $apps, $device, '--case', 'device'],
                    600,
                    check: false,
                )[0],
            fn() => installedPairing(
                $sdk,
                $apps,
                $out,
                $manifest,
                $entry,
                $clients ?: array_keys(PAIRING_CLIENTS),
                $methods ?: PAIRING_METHODS,
            ),
        );
    }
    $work = temporary(sys_get_temp_dir(), 'surface-pairing-');
    try {
        return pairingPreview($sdk, $work, $source, $entry, function ($settings) use ($work, $out, $argv) {
            $env =
                ['SURFACE_ANDROID_TEST_WORK' => "$work/emulator", 'SURFACE_ANDROID_EPHEMERAL' => '1']
                + $settings
                + getenv();
            $process = proc_open(
                [
                    'bash',
                    __DIR__ . '/run-android-emulator.sh',
                    'suite',
                    PHP_BINARY,
                    __FILE__,
                    ...array_slice($argv, 1),
                    '--inside',
                ],
                [STDIN, STDOUT, STDERR],
                $pipes,
                null,
                $env,
            );
            $status = proc_close($process);
            if (is_dir($out)) {
                foreach (['emulator/emulator.log', 'server.log'] as $name) {
                    $lines = file("$work/$name");
                    if ($name !== 'server.log') {
                        $lines = preg_grep('/camera|imagefile|playback/i', $lines);
                    }
                    file_put_contents(
                        "$out/" . basename($name),
                        preg_replace('/[A-Za-z0-9_-]{43,}/', '[redacted]', implode('', $lines)),
                    );
                }
            }
            return $status;
        });
    } finally {
        removeTree($work);
    }
}

if (realpath($argv[0]) === __FILE__) {
    if ($argv === [__FILE__, '--upgrade-server']) {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo explode(':', stream_socket_get_name($server, false))[1], "\n";
        fflush(STDOUT);
        while ($client = stream_socket_accept($server, -1)) {
            stream_set_timeout($client, 5);
            $request = fgets($client, 8192);
            $length = 0;
            while (($header = fgets($client, 8192)) !== false && trim($header) !== '') {
                if (preg_match('/^Content-Length:\s*(\d+)/i', $header, $match)) {
                    $length = (int) $match[1];
                }
            }
            if ($request && str_starts_with($request, 'POST ') && $length <= 1048576) {
                if ($length) {
                    stream_get_contents($client, $length);
                }
                fwrite(
                    $client,
                    "HTTP/1.0 426 Upgrade Required\r\nSurface-Preview-Protocol: 9\r\nContent-Length: 0\r\n\r\n",
                );
            }
            fclose($client);
        }
        exit(1);
    }
    exit(pairingSuite($argv));
}
