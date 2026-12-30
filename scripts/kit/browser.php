<?php

declare(strict_types=1);

require_once __DIR__ . '/../../tests/process.php';

// Run only on disposable hosted machines. Never register or change an OS handler.
ensure(getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_REPOSITORY') === 'SurfacePHP/surface'
    && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN'), 'Expected disposable host without API credentials');
$os = match (PHP_OS_FAMILY) {
    'Windows' => 'windows-x64',
    'Darwin' => 'macos-arm64',
};
$root = realpath(getenv('RUNNER_TEMP') . '/rehearsal/browser');
$exe = realpath($root . ($os === 'windows-x64' ? '/Export/app.exe' : '/Export.app/Contents/MacOS/surface'));
ensure($root && $exe && !file_exists("$root/Project") && !file_exists("$root/sdk"), 'Move build inputs first');
$input = readJson(dirname($root) . '/input.json');
ensure($input->platform === $os && $input->source->sha === getenv('GITHUB_SHA')
    && $input->archive->name === getenv('KIT_NAME') . '.zip', 'Wrong kit');
$home = "$root/profile";
directory($home);
$env = getenv();
foreach (['HOME', 'APPDATA', 'LOCALAPPDATA', 'SURFACE_DATA_DIR'] as $key) {
    $env[$key] = $home;
}
$fixture = hash_file('sha256', __DIR__ . '/browser-app.php');
$binary = hash_file('sha256', $exe);
$results = [];
foreach ([1, 2] as $pass) {
    $out = "$root/launch$pass";
    directory($out);
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    ensure(is_resource($server), 'Missing local listener');
    $address = stream_socket_get_name($server, false);
    $path = '/' . bin2hex(random_bytes(16));
    $env['SURFACE_TEST_OUTPUT'] = $out;
    $env['SURFACE_TEST_URL'] = "http://$address$path";
    // Service the browser while the application is still running. Closing
    // the last window is not equivalent to quitting on every platform.
    $proc = proc_open([$exe], [['pipe', 'r'], ['file', "$out/stdout", 'xb'], ['file', "$out/stderr", 'xb']],
        $pipes, $root, $env, ['bypass_shell' => true]);
    ensure(is_resource($proc), 'Cannot start standalone application');
    fclose($pipes[0]);
    try {
        $received = false;
        $deadline = hrtime(true) + 45_000_000_000;
        $browserDeadline = null;
        do {
            $state = proc_get_status($proc);
            if (!$state['running']) {
                ensure($state['exitcode'] === 0, "Unexpected exit: {$state['exitcode']}");
                $browserDeadline ??= hrtime(true) + 25_000_000_000;
                if ($received || hrtime(true) >= $browserDeadline) {
                    break;
                }
            }
            $read = [$server];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 200000) !== 1) {
                continue;
            }
            $client = stream_socket_accept($server, 1);
            try {
                stream_set_timeout($client, 2);
                $line = fgets($client, 512);
                if ($line === false) {
                    continue;
                }
                if ($line === "GET $path HTTP/1.1\r\n") {
                    $received = true;
                }
                for ($i = 0; $i < 64 && ($header = fgets($client, 4096)) !== false && $header !== "\r\n"; ++$i) {
                    // Do not retain browser headers or credentials.
                }
                fwrite($client, "HTTP/1.1 204 No Content\r\nConnection: close\r\nCache-Control: no-store\r\n\r\n");
            } finally {
                fclose($client);
            }
        } while (hrtime(true) < $deadline);
        $names = is_file("$out/events") ? file("$out/events", FILE_IGNORE_NEW_LINES) : [];
        sort($names);
        echo "Launch $pass: callbacks=", json_encode($names), ' HTTP=', (int) $received,
            ' running=', (int) $state['running'], "\n";
        ensure(!$state['running'], 'Application.quit timed out');
        ensure($names === ['directory', 'info', 'web'], 'Incorrect callback set');
        ensure(is_file("$out/result.json"), 'Missing callbacks');
        $report = readJson("$out/result.json");
        $events = $report->callbacks;
        ensure(count($report->ids) === 3 && count(array_unique($report->ids)) === 3
            && count((array) $events) === 3 && array_all((array) $events, fn($e) => $e->error === null)
            && is_bool($events->web->value), 'Invalid callback values');
        $metadata = $events->info->value;
        ensure((array) $metadata === ['id' => 'dev.surfacephp.test.browser', 'name' => 'Browser',
            'version' => '1.2.3', 'build' => 42, 'development' => true], 'Unexpected metadata');
        $dir = $events->directory->value;
        $normalize = static fn(string $file) => str_replace('\\', '/', $file);
        ensure(is_string($dir) && str_starts_with($normalize($dir), $normalize($home) . '/')
            && !in_array('..', explode('/', $normalize($dir)), true), 'Unexpected profile path');
        directory($dir);
        ensure(str_starts_with($normalize(realpath($dir)), $normalize(realpath($home)) . '/'), 'Escaped profile');
        $marker = "$dir/browser-observed";
        if ($pass === 1) {
            ensure(!file_exists($marker) && file_put_contents($marker, $fixture) === 64, 'Cannot write marker');
        } else {
            ensure(file_get_contents($marker) === $fixture && unlink($marker), 'Cannot recover and delete marker');
        }
        $accepted = $events->web->value;
        $results[] = ['pass' => $pass, 'metadata' => $metadata, 'directory' => 'isolated',
            'storage' => $pass === 1 ? 'created' : 'restored and removed', 'accepted' => $accepted, 'received' => $received];
        echo "$os: ", json_encode(end($results), JSON_THROW_ON_ERROR), "\n";
    } finally {
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, 9);
        }
        proc_close($proc);
        fclose($server);
    }
}
$archive = $input->archive->sha256;
testReport("$root/desktop.json", compact('archive', 'fixture', 'binary', 'os', 'results'));
ensure(array_all($results, fn($row) => $row['accepted'] && $row['received']), 'Loopback browser delivery not confirmed');
echo "PASS $os: two standalone launches, data directory persistence and two observed browser requests\n";
