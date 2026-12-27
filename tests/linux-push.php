<?php

declare(strict_types=1);

require __DIR__ . '/display.php';

$ui = new TestDisplay($argv[1]);
$dir = $ui->dir;
$env = array_intersect_key($ui->env, array_flip([
    'PATH',
    'DISPLAY',
    'SURFACE_TEST_DISPLAY',
    'XAUTHORITY',
    'GDK_BACKEND',
    'XDG_DATA_HOME',
    'XDG_CACHE_HOME',
    'SURFACE_LOCAL_RELEASE',
    'TESSDATA_PREFIX',
])) + [
    'HOME' => $dir,
    'LANG' => 'C.UTF-8',
    'TMPDIR' => $dir,
    'SURFACE_DATA_DIR' => $dir,
    'COMPOSER_DISABLE_NETWORK' => '1',
    'DBUS_SESSION_BUS_ADDRESS' => 'disabled:',
    'GSETTINGS_BACKEND' => 'memory',
    'GTK_A11Y' => 'none',
];
touch("$dir/fixture");
output([SDK, 'new', "$dir/Example"], $dir, $env);
output([SDK, 'plugin', 'add', 'push'], "$dir/Example", $env);
copy(__DIR__ . '/runtime/push/app.php', "$dir/Example/app.php");
output([SDK, 'build', "$dir/Example", "$dir/Bundle"], $dir, $env);
removeTree("$dir/Example");
writeJson("$ui->artifacts/inputs.json", [
    'app' => hash_file('sha256', "$dir/Bundle/app/app.php"),
    'probe' => hash_file('sha256', __FILE__),
    'provider' => hash_file('sha256', __DIR__ . '/ntfy-fixture.php'),
    'host' => hash_file('sha256', "$dir/Bundle/surface.bin"),
]);
$env['SURFACE_NTFY_TOKEN'] = bin2hex(random_bytes(32));
$log = fopen("$ui->artifacts/service.log", 'x');
$provider = proc_open([PHP_BINARY, __DIR__ . '/ntfy-fixture.php'], [STDIN, $log, $log], $pipes, $dir, $env);
try {
    $port = until(static fn() => is_file("$dir/port") ? (int) file_get_contents("$dir/port") : null, 'TLS server', 15);
    $env['SURFACE_NTFY_SERVER'] = "https://127.0.0.1:$port";
    file_put_contents("$dir/bad.pem", "invalid\n");
    foreach ([
        'disabled' => 'Disabled',
        'untrusted' => 'Untrusted',
        'badca' => 'Untrusted',
        'pending' => 'Waiting',
        'stream' => 'Stream verified',
    ] as $case => $expected) {
        $ui->env = $env
        + ['SURFACE_NTFY_TOPIC' => $case === 'disabled' ? 'invalid/path' : 'test-room', 'PUSH_TEST_MODE' => $case];
        if ($case !== 'untrusted') {
            $ui->env['SURFACE_NTFY_CA_FILE'] = $case === 'badca' ? "$dir/bad.pem" : "$dir/ca.pem";
        }
        file_put_contents("$dir/checks", '');
        file_put_contents("$dir/result", '');
        $ui->start(["$dir/Bundle/surface"], 'Subscription fixture', $case);
        $result = until(static fn() => file_get_contents("$dir/result"), "$case result", 22);
        $checks = file("$dir/checks", FILE_IGNORE_NEW_LINES);
        $ui->shot($case);
        writeJson("$ui->artifacts/$case.json", compact('expected', 'result', 'checks'));
        ensure($result === $expected, "$case: $result");
        $ui->visible($case, $expected);
        if ($case === 'pending') {
            until(static fn() => is_file("$dir/waiting-1"), 'Pending registration', 5);
        }
        $before = microtime(true);
        $ui->close();
        ensure((microtime(true) - $before) < 3, 'Blocked closing a subscription');
        if ($case === 'pending') {
            until(static fn() => is_file("$dir/cancelled-1"), 'Interrupted pending registration', 3);
        } elseif ($case !== 'stream') {
            ensure(!is_file("$dir/requests.jsonl"), 'Request sent without a valid configuration and trusted server');
        }
        echo "$case: $result (" . count($checks) . " assertions)\n";
    }
    until(static fn() => is_file("$dir/closed"), 'TLS subscription closed with app', 5);
    $lines = file("$dir/requests.jsonl", FILE_IGNORE_NEW_LINES);
    ensure(count($lines) === 7 && is_file("$dir/cancelled-5"), 'Redirect, missing retry or duplicate registration');
    foreach ($lines as $line) {
        $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        ensure($request['authorized'] && $request['expectedPath'], 'Wrong authorization or reconnect cursor');
    }
    copy("$dir/requests.jsonl", "$ui->artifacts/requests.jsonl");
    foreach (glob("$ui->artifacts/*") as $file) {
        ensure(!str_contains(file_get_contents($file), $env['SURFACE_NTFY_TOKEN']), 'Credential in log');
    }
    echo "Local HTTPS notification stream, retry, duplicate suppression and disconnect passed\n";
} finally {
    stopTest($provider);
}
