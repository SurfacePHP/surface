<?php

declare(strict_types=1);

require __DIR__ . '/display.php';

// Use a private display and an empty workspace, and refuse to talk to an
// already running Studio. The browser driver uses its own temporary profile.
function studioPortFree(): bool
{
    // A refused connection is the normal result. Other errors must stop the test.
    set_error_handler(static fn() => true, E_WARNING);
    try {
        $socket = stream_socket_client('tcp://127.0.0.1:8731', $errno, $error, 0.2);
    } finally {
        restore_error_handler();
    }
    if ($socket !== false) {
        fclose($socket);
        return false;
    }
    ensure($errno === 111, "Unable to probe Studio on Linux: $error ($errno)");
    return true;
}

ensure(studioPortFree(), 'Stop the existing Studio before using its test port');
$ui = new TestDisplay($argv[1]);
$home = $ui->dir;
$output = $ui->artifacts;
directory("$home/blocked");
foreach (['surface', 'composer', 'php', 'curl', 'git', 'cargo'] as $tool) {
    file_put_contents("$home/blocked/$tool", "#!/bin/sh\necho $tool >> \"\$HOME/external\"\nexit 78\n");
    chmod("$home/blocked/$tool", 0755);
}
if ($imageTool = getenv('SURFACE_TEST_MAGICK')) {
    ensure(is_executable($imageTool) && symlink($imageTool, "$home/blocked/magick"), 'Invalid image tool');
}
$ui->env =
    [
        'HOME' => $home,
        'PATH' => "$home/blocked:/usr/bin:/bin",
        'LANG' => 'C.UTF-8',
        'TMPDIR' => $home,
        'COMPOSER_HOME' => "$home/composer",
        'COMPOSER_DISABLE_NETWORK' => '1',
        'SURFACE_STUDIO_DATA' => "$home/Данные Studio",
        'SURFACE_X11_PROBE' => realpath(__DIR__ . '/x11/target/debug/surface-x11-probe'),
    ] + array_intersect_key($ui->env, array_flip([
        'DISPLAY',
        'XAUTHORITY',
        'GDK_BACKEND',
        'XDG_CACHE_HOME',
        'XDG_DATA_HOME',
        'SURFACE_TEST_DISPLAY',
        'SURFACE_PLAYWRIGHT',
        'SURFACE_CHROMIUM',
        'SURFACE_PLUGIN_CATALOG',
        'SURFACE_PLUGIN_CATALOG_SHA256',
        'SURFACE_LOCAL_RELEASE',
        'SURFACE_STUDIO_TEST_PLUGIN',
        'SURFACE_TEST_STUDIO_DEB',
    ]));
$node = trim(output(['which', 'node']));
$log = fopen("$output/studio.log", 'w');
$start = [SDK, 'studio', '--no-open'];
if (isset($argv[2])) {
    $launcher = realpath($argv[2]);
    ensure($launcher && is_file($launcher), 'Expected local Studio launcher');
    $ui->env['SURFACE_V1_HOME'] = "$home/Local SDK Ω";
    unset(
        $ui->env['SURFACE_PLUGIN_CATALOG'],
        $ui->env['SURFACE_PLUGIN_CATALOG_SHA256'],
        $ui->env['SURFACE_LOCAL_RELEASE'],
    );
    foreach (['SURFACE_V1_PUBLIC', 'SURFACE_V1_PRIVATE'] as $key) {
        if ($path = getenv($key)) {
            $ui->env[$key] = realpath($path) ?: throw new RuntimeException("Invalid $key");
        }
    }
    $start = ['sh', $launcher, '--no-open'];
}
$server = proc_open($start, [STDIN, $log, $log], $pipes, $home, $ui->env);
try {
    until(
        static function () use ($server, $output) {
            ensure(proc_get_status($server)['running'], 'Studio exited before startup');
            return str_contains(file_get_contents("$output/studio.log"), 'Surface Studio: http://127.0.0.1:8731/');
        },
        'Studio startup',
        isset($argv[2]) ? 90 : 15,
    );
    $version = trim(file_get_contents(dirname(SDK) . '/sdk-version'));
    if (isset($launcher)) {
        $installed = $ui->env['SURFACE_V1_HOME'] . '/sdk';
        foreach (['surface', 'sdk-version', 'catalog.sha256', 'studio/studio-version'] as $file) {
            ensure(
                is_file("$installed/$file")
                && hash_file('sha256', "$installed/$file") === hash_file('sha256', dirname(SDK) . "/$file"),
                "Launcher installed an unexpected SDK: $file",
            );
        }
    }
    // Chromium places SingletonSocket under TMPDIR. A nested display home
    // can exceed the 108-byte Unix socket limit in a larger test suite.
    $browserEnv = ['TMPDIR' => sys_get_temp_dir()] + $ui->env;
    $driver = proc_open(
        [$node, __DIR__ . '/studio-browser.mjs', $home, $output, $version],
        [STDIN, STDOUT, STDERR],
        $pipes,
        $home,
        $browserEnv,
    );
    ensure(proc_close($driver) === 0, 'Studio browser test failed');
} finally {
    stopTest($server);
    fclose($log);
}
until(studioPortFree(...), 'Stop Studio', 8);
ensure(!is_file("$home/external"), 'Studio used a global development tool');
$project = "$home/Моё приложение";
ensure(is_file("$project/app.php"), 'Studio removed project files');
removeTree($project);
if (isset($launcher)) {
    removeTree($ui->env['SURFACE_V1_HOME']);
}
run(['unzip', '-q', "$output/application.zip", '-d', "$home/export"]);
$bundle = "$home/export/Application";
$cli = "$bundle/surface";
ensure(is_executable($cli), 'Lost executable permissions in Studio ZIP');
ensure(!is_file("$bundle/app/.env.local") && !file_exists("$bundle/app/.surface"), 'Unexpected local files in ZIP');
ensure(is_file("$bundle/lib/plugins/libsurface_plugin_device.so"), 'Missing Device plugin');
$snapshot = output([$cli, '--check'], $home, $ui->env);
ensure(str_contains(strtolower($snapshot), 'updated linux') && str_contains($snapshot, 'Count: 2'), 'Bad export');
if (getenv('SURFACE_TEST_STUDIO_DEB') === '1') {
    $deb = "$output/application.deb";
    $id = trim(output(['dpkg-deb', '-f', $deb, 'Package']));
    ensure(
        $id === 'dev.surfacephp.app' && trim(output(['dpkg-deb', '-f', $deb, 'Version'])) === '1.0.0',
        'Wrong DEB profile',
    );
    run(['dpkg-deb', '-x', $deb, "$home/deb"]);
    $installed = "$home/deb/opt/$id";
    ensure(!file_exists("$installed/app/.env.local") && !file_exists("$installed/app/.surface"), 'Local files in DEB');
    $files = [];
    foreach (['surface', 'surface.bin', 'app/app.php', 'lib/plugins/libsurface_plugin_device.so'] as $file) {
        $files[$file] = hash_file('sha256', "$installed/$file");
        ensure($files[$file] === hash_file('sha256', "$bundle/$file"), "DEB differs from ZIP: $file");
    }
    $check = output(["$installed/surface", '--check'], $home, $ui->env);
    ensure(str_contains(strtolower($check), 'updated linux') && str_contains($check, 'Count: 2'), 'Bad DEB export');
    file_put_contents("$output/observations.json", json_encode([
        'package' => $id,
        'version' => '1.0.0',
        'deb' => hash_file('sha256', $deb),
        'files' => $files,
        'driver' => hash_file('sha256', __DIR__ . '/studio-browser.mjs'),
        'test' => hash_file('sha256', __FILE__),
    ], JSON_THROW_ON_ERROR));
    echo "Studio DEB: verified metadata, files and extracted application\n";
}
$ui->start([$cli], 'My Surface App', 'standalone');
$ui->visible('exported', 'Updated linux');
$ui->command('click', ...readJson("$output/increment.json"));
$ui->visible('exported-click', 'Count: 1');
$ui->close();
echo 'Studio ZIP SHA-256: ' . hash_file('sha256', "$output/application.zip") . "\n";
echo "Studio stopped; independent ZIP launched and accepted input after removing the project\n";
