<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';

function privateDisplay(string $home, array &$env, string $out): void
{
    $number = array_find(
        range(110, 164),
        fn($n) => !file_exists("/tmp/.X11-unix/X$n") && !file_exists("/tmp/.X$n-lock"),
    );
    ensure($number !== null && !isset($env['DISPLAY']), 'Expected an unused private display');
    $auth = "$home/Xauthority";
    touch($auth);
    chmod($auth, 0600);
    $env += [
        'DISPLAY' => ":$number",
        'SURFACE_TEST_DISPLAY' => ":$number",
        'XAUTHORITY' => $auth,
        'GDK_BACKEND' => 'x11',
    ];
    $process = proc_open(['xauth', '-f', $auth, 'source', '-'], [['pipe', 'r'], STDOUT, STDERR], $pipes, $home, $env);
    fwrite($pipes[0], "add :$number . " . bin2hex(random_bytes(16)) . "\n");
    fclose($pipes[0]);
    ensure(proc_close($process) === 0, 'Cannot initialize private Xauthority');
    $log = fopen("$out/x11.log", 'xb');
    $server = proc_open(
        [
            getenv('SURFACE_TEST_XVFB') ?: 'Xvfb',
            ":$number",
            '-screen',
            '0',
            '1024x768x24',
            '-auth',
            $auth,
            '-nolisten',
            'tcp',
            '-noreset',
        ],
        [STDIN, $log, $log],
        $pipes,
        $home,
        $env,
    );
    fclose($log);
    register_shutdown_function(stopTest(...), $server);
    until(fn() => file_exists("/tmp/.X11-unix/X$number"), 'Private X11 display', 8);
    ensure(proc_get_status($server)['running'], 'Private display exited');
}
