<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
$args = androidArgs('dev.surfacephp.go', 'go-api-test');
$dir = workspace('go');
$entry = "$dir/app.php";
$source = <<<'APP'
    <?php
    require getenv('SURFACE_AUTOLOAD');
    file_put_contents(__DIR__.'/worker.tmp', (string) getmypid());
    $restarted = is_file(__DIR__.'/restart.tmp');
    $count = new Surface\Signal(0);
    $version = new Surface\Signal('Checking', key: false);
    $canvas = new Surface\Signal('Checking canvas', key: false);
    $path = (new Surface\Path2D())->rect(0, 0, 20, 20);
    Surface\Nsh::call('Canvas.hitTest', [[], 10, 10, 'fill', $path], static function ($hit, $error) use ($canvas): void {
        $canvas->value = $hit === true && $error === null ? 'Canvas verified' : 'Canvas failed';
    });
    Surface\SystemWindow::brightness(0.4);
    Surface\Native::request('force_update', 'check', ['minimum' => 1])->then(
        static function ($result) use ($version): void {
            if ($result['installed'] >= 1 && !$result['required']) $version->value = 'Build verified';
        },
    );
    Surface\App::run(fn () => new Surface\Column('root', [
        new Surface\Text('title', 'Remote counter'),
        new Surface\Text('count', 'Count: '.$count->get()),
        new Surface\Button('increment', 'Increment', fn () => $count->value++),
        new Surface\Text('version', $version->get()),
        new Surface\Text('worker', $restarted ? 'Worker restarted' : 'Worker ready'),
        new Surface\Text('screen', Surface\App::screen()?->breakpoint() ?? 'Measuring'),
        new Surface\Text('canvas', $canvas->get()),
    ], padding: 24, spacing: 12));
    APP;
file_put_contents($entry, $source);
$sdk = getenv('SURFACE_SDK') ?: ROOT . '/dist/surface-sdk-dev/surface';
[$server, $url, $token, $pipes] = startPreview($sdk, $dir, 8765);
try {
    ensure($url === 'http://127.0.0.1:8765', 'Unexpected server');
    adb('reverse', 'tcp:8765', 'tcp:8765');
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.CAMERA');
    $package = deviceShell('dumpsys', 'package', PACKAGE);
    $version = readJson(ROOT . '/scripts/component-versions.json')->go;
    ensure($version !== '' && str_contains($package, "versionName=$version\n"), 'Surface Go version mismatch');
    launch();
    $pid = deviceShell('pidof', PACKAGE);
    waitText('Surface Go', 'pairing');
    waitText('Enter server manually', 'scanner-button', ['server', -130]);
    waitText('Cancel', 'scanner-open');
    pressKey('4');
    waitText('Enter server manually', 'scanner-cancelled');
    waitText('Settings', 'settings-navigation', 'Settings');
    waitText('Appearance', 'settings');
    waitText('Home', 'home-navigation', 'Home');
    waitText('Enter server manually', 'manual-navigation', 'manually');
    waitText('Pairing token', 'manual', ['token', 100]);
    usleep(500000);
    foreach (str_split($token) as $char) {
        deviceShell('input', 'text', $char);
        usleep(50000);
    }
    pressKey('4');
    usleep(800000);
    waitText('Back to Home', 'token', ['Back', -125]);
    waitText('compact', 'measured');
    ensure(str_contains(deviceShell('dumpsys', 'window', 'windows'), 'sbrt=0.4'), 'Brightness not applied');
    waitText('Count: 0', 'connected', ['Count:', 120]);
    waitText('Count: 1', 'incremented');
    waitText('Build verified', 'plugin');
    waitText('Canvas verified', 'path-hit-test');
    file_put_contents($entry, str_replace('Remote counter', 'Updated counter', $source));
    waitText('Updated counter', 'reloaded');
    waitText('compact', 'reloaded-screen');
    waitText('Count: 1', 'preserved');
    adb('reverse', '--remove', 'tcp:8765');
    try {
        waitText('Reconnecting', 'offline');
        file_put_contents($entry, str_replace('Remote counter', 'Recovered counter', $source));
    } finally {
        adb('reverse', 'tcp:8765', 'tcp:8765');
    }
    waitText('Recovered counter', 'reconnected');
    waitText('Count: 1', 'recovered-state');
    waitText('Worker ready', 'worker-ready');
    $original = (int) file_get_contents("$dir/worker.tmp");
    touch("$dir/restart.tmp");
    $parent = proc_get_status($server)['pid'];
    ensure(
        $original > 1
        && $parent > 1
        && str_contains(file_get_contents("/proc/$original/cmdline"), $entry)
        && preg_match('/^PPid:\s*' . $parent . '$/m', file_get_contents("/proc/$original/status")),
        'Unexpected preview worker',
    );
    ensure(posix_kill($original, SIGTERM), 'Cannot stop worker');
    waitText('Worker restarted', 'worker-restarted');
    ensure((int) file_get_contents("$dir/worker.tmp") !== $original, 'Worker not restarted');
    waitText('Build verified', 'worker-plugin');
    waitText('Canvas verified', 'worker-path-hit-test');
    waitText('compact', 'restarted-screen');
    waitText('Count: 1', 'worker-state', ['Count:', 120]);
    waitText('Count: 2', 'worker-interactive');
    waitText('Home', 'return-navigation', 'Home');
    waitText('Recently opened', 'returned');
    ensure(!str_contains(deviceShell('dumpsys', 'window', 'windows'), 'sbrt=0.4'), 'Brightness not restored');
    echo "Surface Go: scanner, pairing, events, reload, reconnect and worker restart passed\n";
} finally {
    stopTest($server);
    adb('reverse', '--remove', 'tcp:8765');
    if (isset($pid) && ctype_digit($pid)) {
        file_put_contents(ARTIFACTS . '/logcat.txt', adb('logcat', '-d', '--pid', $pid));
    }
}
