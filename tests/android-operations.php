<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038'
    && getenv('SURFACE_ANDROID_TEST_WORK'),
    'Requires a disposable emulator',
);
[, $apk, $name] = $argv;
$id = match ($name) {
    'biometrics' => 'bioprobe',
    'admob' => 'demoannouncements',
};
android("dev.surfacephp.$id", dirname($apk) . "/$name-test");
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Use a test emulator');

function offline(): bool
{
    $wifi = deviceShell('settings', 'get', 'global', 'wifi_on');
    $mobile = deviceShell('settings', 'get', 'global', 'mobile_data');
    $routes = [];
    foreach (['-4', '-6'] as $family) {
        $table = deviceShell('ip', $family, 'route', 'show', 'table', 'all');
        preg_match_all('/^default\s.*$/m', $table, $matches);
        $routes[$family] = $matches[0];
    }
    $airplane = deviceShell('settings', 'get', 'global', 'airplane_mode_on');
    $active = (bool) preg_match('/Active default network:\s*[0-9]+/', deviceShell('dumpsys', 'connectivity'));
    file_put_contents(
        ARTIFACTS . '/network.jsonl',
        json_encode(compact('wifi', 'mobile', 'airplane', 'routes', 'active')) . "\n",
        FILE_APPEND,
    );
    // Android keeps the user's mobile-data preference and a discard route to
    // dummy0 in airplane mode. Check the actual radio and routing state.
    return $wifi === '0'
    && $airplane === '1'
    && !$active
    && array_all([...$routes['-4'], ...$routes['-6']], static fn($line) => str_starts_with(
        $line,
        'default dev dummy0 ',
    ));
}

function operation(string $name, string $expected, int $seconds = 20): void
{
    static $observed = [];
    $index = count($observed);
    $start = microtime(true);
    tapNode(appButton($name));
    until(
        static function () use ($expected) {
            foreach (nodes() as $node) {
                if ($node['package'] !== PACKAGE) {
                    continue;
                }
                ensure(!str_starts_with($node['text'], 'Failed:'), $node['text']);
                if ($node['text'] === $expected) {
                    return true;
                }
            }
            return false;
        },
        "$name: $expected",
        $seconds,
    );
    $screenshot = capture("$index-$name");
    $observed[] = [
        'action' => $name,
        'result' => $expected,
        'seconds' => round(microtime(true) - $start, 2),
        'screen' => basename($screenshot),
        'sha256' => hash_file('sha256', $screenshot),
    ];
    file_put_contents(ARTIFACTS . '/steps.json', json_encode($observed, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    echo "$index $name: $expected\n";
}

try {
    // A fresh AVD can finish its telephony setup after sys.boot_completed.
    // Only install the test app once the emulator has no default route.
    deviceShell('cmd', 'connectivity', 'airplane-mode', 'enable');
    until(
        static function () {
            if (offline()) {
                return true;
            }
            deviceShell('svc', 'wifi', 'disable');
            deviceShell('svc', 'data', 'disable');
            return false;
        },
        'Disable networking',
        35,
        500000,
    );
    adb('install', $apk);
    launch();
    if ($name === 'admob') {
        operation('Before', 'Initialization required');
        operation('Initialize', 'Demo ready', 50);
        operation('Invalid', 'Invalid units rejected');
        operation('Banner', 'Banner unavailable', 52);
        operation('Hide', 'Banner removed');
        operation('Interstitial', 'Interstitial unavailable', 52);
        operation('Rewarded', 'Rewarded unavailable', 52);
        pressKey('HOME');
        deviceShell('am', 'start', '-W', '-n', ACTIVITY);
        operation('Banner', 'Banner unavailable', 52);
        operation('Hide', 'Banner removed');
        launch();
        operation('Before', 'Initialization required');
    } else {
        operation('Invalid', 'Bad titles rejected');
        operation('Available', 'No enrolled reader');
        operation('Unavailable', 'Unavailable twice');
        launch();
        operation('Unavailable', 'Unavailable twice');
    }
    ensure(offline(), 'Network became available');
} catch (Throwable $error) {
    file_put_contents(ARTIFACTS . '/failure-nodes.json', json_encode(nodes(), JSON_PRETTY_PRINT));
    throw $error;
}
