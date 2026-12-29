<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/support.php';

function busFixture(array &$argv, string $fixture, array $packages, Closure $exercise): void
{
    umask(0077);
    $portal = $fixture === 'portals';
    $report = $portal ? array_splice($argv, 2, 1)[0] : null;
    $args = options(['session', 'cache'], ['timeout']);
    $sdk = realpath($args[0]);
    ensure($sdk && is_executable($sdk), 'Expected installed SDK');
    if (!isset($args['session'])) {
        $work = workspace($fixture);
        touch("$work/.bus-fixture");
        $env =
            [
                'HOME' => $work,
                'TMPDIR' => $work,
                'LANG' => 'C.UTF-8',
                'PATH' => getenv('PATH'),
                'COMPOSER_DISABLE_NETWORK' => '1',
            ] + array_intersect_key(getenv(), ['SURFACE_LOCAL_RELEASE' => true]);
        if (isset($args['cache'])) {
            ensure(is_dir($args['cache']), 'Missing plugin cache');
            $env['SURFACE_PLUGIN_CACHE'] = realpath($args['cache']);
        }
        $cmd = ['dbus-run-session', '--', PHP_BINARY, realpath($argv[0]), $sdk];
        if ($portal) {
            touch("$work/.portal-fixture");
            mkdir($report, 0700, true);
            $cmd[] = realpath($report);
        }
        if ($headers = getenv('SURFACE_TEST_GLIB')) {
            $flags = [
                "-I$headers/include/glib-2.0",
                "-I$headers/lib/x86_64-linux-gnu/glib-2.0/include",
                '-l:libgio-2.0.so.0',
                '-l:libgobject-2.0.so.0',
                '-l:libglib-2.0.so.0',
            ];
        } else {
            $flags = preg_split(
                '/\s+/',
                trim(testProcess(['pkg-config', '--cflags', '--libs', 'gio-2.0'], 10, $work, $env)[1]),
            );
        }
        testProcess(
            ['cc', '-Wall', '-Werror', __DIR__ . '/linux-bus.c', '-o', "$work/service", ...$flags],
            45,
            $work,
            $env,
        );
        [$exit, $out, $err] = testProcess(
            [...$cmd, '--session', $work, ...(isset($args['timeout']) ? ['--timeout'] : [])],
            $portal ? 320 : 150,
            $work,
            $env,
            false,
        );
        echo $out;
        fwrite(STDERR, $err);
        ensure($exit === 0, "$fixture session failed: $exit");
        return;
    }
    $work = $args['session'];
    ensure(
        $work === getcwd()
        && $work === getenv('HOME')
        && is_file("$work/.bus-fixture")
        && getenv('DBUS_SESSION_BUS_ADDRESS'),
        'Expected disposable home and session bus',
    );
    $env =
        ['DBUS_SYSTEM_BUS_ADDRESS' => getenv('DBUS_SESSION_BUS_ADDRESS'), 'XDG_DATA_HOME' => "$work/data"] + getenv();
    if ($portal) {
        $env['SURFACE_APP_ID'] = 'dev.surfacephp.portals';
    }
    $project = "$work/Test project";
    $bundle = "$work/Standalone";
    testProcess([$sdk, 'new', $project], 30, $work, $env);
    testProcess([$sdk, 'plugin', 'add', ...$packages], 45, $project, $env);
    copy(__DIR__ . "/runtime/$fixture/app.php", "$project/app.php");
    copy(__DIR__ . '/runtime/operations.php', "$project/operations.php");
    testProcess([$sdk, 'build', $project, $bundle], 60, $work, $env);
    removeTree($project);
    $hashes = [];
    foreach ([
        $argv[0],
        __FILE__,
        __DIR__ . '/linux-bus.c',
        "$bundle/app/app.php",
        "$bundle/app/operations.php",
        "$bundle/surface.bin",
        ...glob("$bundle/lib/plugins/*.so"),
    ] as $file) {
        $hashes[basename($file)] = hash_file('sha256', $file);
    }
    foreach ($packages as $name) {
        ensure(isset($hashes["libsurface_plugin_$name.so"]), "Missing plugin: $name");
    }
    $service = proc_open(["$work/service", $fixture], [STDIN, STDOUT, STDERR], $pipes, $work, $env);
    try {
        until(
            static function () use ($service) {
                ensure(proc_get_status($service)['running'], 'GIO fixture failed to start');
                return is_file('ready');
            },
            'GIO fixture',
            5,
            20000,
        );
        $exercise($work, $bundle, $env, $hashes, isset($args['timeout']), $report);
        ensure(proc_get_status($service)['running'], 'GIO fixture terminated unexpectedly');
    } finally {
        stopTest($service);
    }
}
