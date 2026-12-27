<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/support.php';

function testSecretService(string $sdk, string $work): void
{
    ensure(
        getenv('DBUS_SESSION_BUS_ADDRESS')
        && getenv('HOME') === $work
        && getcwd() === $work
        && getenv('XDG_DATA_HOME') === "$work/data"
        && getenv('XDG_RUNTIME_DIR') === "$work/run"
        && is_file("$work/.test-home")
        && !file_exists("$work/data/keyrings"),
        'Refusing to use a login keyring',
    );
    $project = "$work/Test project";
    $bundle = "$work/Standalone";
    $id = 'dev.surfacephp.teststorage';
    $env = ['SURFACE_APP_ID' => $id] + getenv();
    testProcess([$sdk, 'new', $project], 30, $work, $env);
    testProcess([$sdk, 'plugin', 'add', 'secure-storage'], 45, $project, $env);
    $fixture = __DIR__ . '/runtime/secure-storage/app.php';
    copy($fixture, "$project/app.php");
    testProcess([$sdk, 'build', $project, $bundle], 45, $work, $env);
    removeTree($project);
    ensure(trim(file_get_contents("$bundle/app-id")) === $id, 'App identifier mismatch');
    $daemon = proc_open(
        ['gnome-keyring-daemon', '--foreground', '--unlock', '--components=secrets', "--control-directory=$work/ring"],
        [['pipe', 'r'], ['file', '/dev/null', 'w'], STDERR],
        $pipes,
        $work,
        $env,
    );
    try {
        ensure(fwrite($pipes[0], bin2hex(random_bytes(32))) === 64, 'Cannot initialize test keyring');
        fclose($pipes[0]);
        testProcess(['gdbus', 'wait', '--session', '--timeout', '15', 'org.freedesktop.secrets'], 18);
        ensure(
            proc_get_status($daemon)['running'] && is_file("$work/data/keyrings/login.keyring"),
            'Isolated keyring was not initialized',
        );
        echo
            'Fixture: ',
            hash_file('sha256', $fixture),
            ' plugin: ',
            hash_file('sha256', "$bundle/lib/plugins/libsurface_plugin_secure_storage.so"),
            "\n";
        foreach ([
            ['unavailable', 'Unavailable', false],
            ['create',      'Created',     false],
            ['absent',      'Isolated',    true],
            ['remove',      'Removed',     false],
            ['absent',      'Isolated',    false],
        ] as [$operation, $expected, $other]) {
            file_put_contents("$bundle/app-id", $id . ($other ? '.other' : '') . "\n");
            $child = ['SURFACE_STORAGE_PROBE' => $operation] + $env;
            if ($operation === 'unavailable') {
                $child['DBUS_SESSION_BUS_ADDRESS'] = "unix:path=$work/unavailable";
            }
            [$code, $out] = testProcess(["$bundle/surface", '--check'], 20, $work, $child, false);
            ensure(
                $code === 0 && str_contains($out, "Storage result: $expected"),
                "$operation did not return $expected; exit $code",
            );
            echo "$operation $expected\n";
        }
    } finally {
        stopTest($daemon);
    }
}

umask(0077);
$args = options(['session']);
$sdk = realpath($args[0]);
ensure($sdk && is_executable($sdk), 'Expected installed SDK');
if (isset($args['session'])) {
    testSecretService($sdk, $args['session']);
} else {
    $work = workspace('secret-service');
    touch("$work/.test-home");
    foreach (['data', 'run', 'ring', 'cache', 'config'] as $dir) {
        mkdir("$work/$dir", 0700);
    }
    $env =
        [
            'HOME' => $work,
            'PATH' => getenv('PATH'),
            'LANG' => 'C.UTF-8',
            'TMPDIR' => $work,
            'XDG_CONFIG_HOME' => "$work/config",
            'XDG_DATA_HOME' => "$work/data",
            'XDG_CACHE_HOME' => "$work/cache",
            'XDG_RUNTIME_DIR' => "$work/run",
            'COMPOSER_DISABLE_NETWORK' => '1',
        ] + array_intersect_key(getenv(), ['SURFACE_LOCAL_RELEASE' => true]);
    echo testProcess(['dbus-run-session', '--', PHP_BINARY, __FILE__, $sdk, '--session', $work], 150, $work, $env)[1];
}
