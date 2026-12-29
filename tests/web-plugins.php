<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

const WEB_PLUGIN_ROUTES = [
    'device.info',
    'text_to_speech.speak',
    'text_to_speech.isSpeaking',
    'text_to_speech.poll',
    'files.open',
    'files.poll',
];

function webChild(int $pid, string $tool): bool
{
    ensure($pid > 1, 'Invalid helper PID');
    $bytes = testCommandLine($pid);
    return $bytes !== false && in_array($tool, explode("\0", $bytes), true);
}

function webScenario(string $home, string $bundle, array $env, string $action): array
{
    foreach (['response', 'tts-pids', 'picker-pid'] as $name) {
        if (is_file("$home/$name")) {
            unlink("$home/$name");
        }
    }
    $env['PATH'] = "$home/bin";
    $env['SURFACE_OPERATION_PROBE'] = $action;
    $env['SURFACE_WEB_SOCKET'] = 'ignored';
    $socketRoot = $home;
    if ($action === 'restart') {
        $env['TMPDIR'] = "$bundle/" . str_repeat('Ω', 50);
        mkdir($env['TMPDIR'], 0700);
        $socketRoot = '/tmp';
    }
    $proc = proc_open(
        ["$bundle/surface", '--check'],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
        $home,
        $env,
    );
    ensure(is_resource($proc), 'Cannot launch Web host');
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $deadline = hrtime(true) + (($action === 'crash' ? 7 : 10) * 1e9);
    $killed = false;
    try {
        while (($status = proc_get_status($proc))['running']) {
            // Keep the access log in memory; it may contain the handshake token.
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            ensure(hrtime(true) < $deadline, 'Web check timed out');
            if (!$killed && $action === 'crash' && is_file("$home/response")) {
                $killed = proc_terminate($proc, SIGKILL);
                $deadline = hrtime(true) + 10e9;
            }
            usleep(20000);
        }
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
    } finally {
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, SIGKILL);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    if ($action === 'crash') {
        ensure(
            $killed && $status['signaled'] && $status['termsig'] === SIGKILL,
            'Web host not interrupted during pending request',
        );
    } else {
        ensure(
            $status['exitcode'] === 0
            && str_contains($out, 'Surface web check passed (HTTP 200)')
            && !str_contains($err, 'Fatal error')
            && !str_contains($err, 'Warning:'),
            'Web check failed',
        );
    }
    $response = readJson("$home/response");
    $checks = $response->checks;
    if ($action === 'disabled') {
        ensure($checks === ['disabled'] && !$response->socket, 'Unexpected default bridge');
    } else {
        ensure(count($checks) === ($action === 'no-poll' ? 6 : 7), 'Missing operation checks');
        ensure(
            dirname($response->socket, 2) === $socketRoot && basename($response->socket) === 'native',
            'Unexpected socket path',
        );
        if ($action !== 'crash') {
            ensure(!file_exists(dirname($response->socket)), 'Socket directory retained at shutdown');
            $checks[] = 'socket removed';
        }
    }
    $tracked = [[$response->pid, "$bundle/php.bin"]];
    if (!in_array($action, ['disabled', 'no-poll'], true)) {
        foreach (['tts-pids' => 'espeak-ng', 'picker-pid' => 'zenity'] as $name => $helper) {
            $lines = file("$home/$name", FILE_IGNORE_NEW_LINES);
            ensure(count($lines) === 1, 'Unexpected helper invocations');
            $tracked[] = [(int) $lines[0], "$home/bin/$helper"];
        }
    }
    $deadline = hrtime(true) + 1e9;
    while (array_any($tracked, fn($pair) => webChild(...$pair)) && hrtime(true) < $deadline) {
        usleep(20000);
    }
    $orphans = [];
    foreach ($tracked as [$pid, $tool]) {
        if (webChild($pid, $tool)) {
            posix_kill($pid, SIGKILL);
            $orphans[] = basename($tool);
        }
        $checks[] = basename($tool) . ' exited';
    }
    ensure(!$orphans, 'Orphaned helpers: ' . implode(', ', $orphans));
    return $checks;
}

function webPlugins(string $sdk, string $home, string $out): int
{
    $app = "$home/Web Ω";
    $env =
        [
            'HOME' => $home,
            'PATH' => getenv('PATH'),
            'LANG' => 'C.UTF-8',
            'TMPDIR' => $home,
            'XDG_DATA_HOME' => "$home/data",
            'XDG_CACHE_HOME' => "$home/cache",
            'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_HOME' => "$home/composer",
        ] + array_intersect_key(getenv(), ['SURFACE_LOCAL_RELEASE' => true]);
    $cli = fn(...$args) => testProcess([$sdk, ...$args], 90, is_dir($app) ? $app : $home, $env);
    $cli('init', $app, '--hybrid');
    $cli('plugin', 'add', 'device', 'files', 'text-to-speech');
    copy(__DIR__ . '/runtime/web-plugins/index.php', "$app/public/index.php");
    $settings = readJson("$app/surface.web.json");
    $settings->native = WEB_PLUGIN_ROUTES;
    $libraries = ['libsurface_plugin_device.so', 'libsurface_plugin_files.so', 'libsurface_plugin_text_to_speech.so'];
    foreach (['web', 'hybrid'] as $mode) {
        $settings->mode = $mode;
        writeJson("$app/surface.web.json", $settings);
        $cli('build', $app, "$home/$mode");
        ensure(
            hash_file('sha256', "$home/$mode/lib/libphp.so") === hash_file('sha256', dirname($sdk) . '/lib/libphp.so'),
            'Application lost the SDK libphp',
        );
        ensure(array_slice(scandir("$home/$mode/lib/plugins"), 2) === $libraries, 'Wrong Web plugin libraries');
    }
    removeTree($app);
    touch("$home/fixture");
    mkdir("$home/bin", 0700);
    foreach (['bash', 'dirname'] as $tool) {
        symlink(trim(output(['sh', '-c', 'command -v "$1"', 'tool', $tool])), "$home/bin/$tool");
    }
    foreach (['zenity', 'espeak-ng'] as $tool) {
        copy(__DIR__ . '/web-plugin-helper.php', "$home/bin/$tool");
        chmod("$home/bin/$tool", 0700);
    }
    $report = ['host' => php_uname(), 'command' => $_SERVER['argv'], 'tests' => []];
    foreach ([
        'web/surface-web.bin',
        'web/app/public/index.php',
        'hybrid/surface.bin',
        'web/lib/libphp.so',
        'hybrid/lib/libphp.so',
        ...array_map(fn($name) => "web/lib/plugins/$name", $libraries),
        'bin/espeak-ng',
        'bin/zenity',
    ] as $path) {
        $report['input'][$path] = hash_file('sha256', "$home/$path");
    }
    foreach (['web', 'hybrid'] as $mode) {
        $config = "$home/$mode/app/surface.web.json";
        $settings = readJson($config);
        ensure($settings->native === WEB_PLUGIN_ROUTES, 'Lost configured allowlist');
        foreach (['disabled', 'no-poll', 'allowed', 'crash', 'restart'] as $action) {
            $settings->native = $action === 'disabled'
                ? []
                : array_values(array_filter(
                    WEB_PLUGIN_ROUTES,
                    fn($route) => $action !== 'no-poll' || !str_ends_with($route, '.poll'),
                ));
            writeJson($config, $settings);
            $key = "$mode/$action";
            try {
                $checks = webScenario($home, "$home/$mode", $env, $action);
                $report['tests'][$key] = ['status' => 'PASS', 'checks' => $checks];
            } catch (Throwable $error) {
                $report['tests'][$key] = ['status' => 'FAIL', 'reason' => $error->getMessage()];
            }
            echo "$key ", $report['tests'][$key]['status'], ' ', $report['tests'][$key]['reason'] ?? '', "\n";
            writeJson("$out/results.json", $report);
        }
    }
    return (int) in_array('FAIL', array_column($report['tests'], 'status'), true);
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure(
        $argc === 3 && is_executable($argv[1]) && !file_exists($argv[2]) && !is_link($argv[2]),
        'Expected SDK and fresh report directory',
    );
    mkdir($argv[2], 0700, true);
    // Linux sun_path allows 107 bytes plus NUL. Nested acceptance directories
    // can leave too little room for /bridge-<24 hex>/surface-<24 hex>/native.
    $base = realpath(sys_get_temp_dir());
    $suffix = strlen('/bridge-/surface-/native') + 48;
    $work = temporary((strlen($base) + $suffix) <= 107 ? $base : '/tmp', 'bridge-');
    try {
        $result = webPlugins(realpath($argv[1]), $work, $argv[2]);
    } finally {
        removeTree($work);
    }
    exit($result);
}
