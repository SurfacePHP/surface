<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
android('dev.surfacephp.pluginsprobe', ROOT . '/.surface/android', $argv[1], $argv[2]);
ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && $argv[1] === 'emulator-5560'
    && $argv[2] === '5038'
    && deviceShell('getprop', 'ro.kernel.qemu') === '1',
    'Requires a disposable emulator',
);
adb('logcat', '-c');
adb('install', '-r', $argv[3]);
$installed = is_file(dirname($argv[3]) . '/results.json') ? installedAndroidBuild($argv[3]) : null;
foreach (['BLUETOOTH_SCAN', 'BLUETOOTH_CONNECT'] as $permission) {
    deviceShell('pm', 'grant', PACKAGE, "android.permission.$permission");
}
deviceShell('cmd', 'bluetooth_manager', 'enable');
deviceShell('am', 'start', '-W', '-n', ACTIVITY);
function peripheralButton(): array
{
    return until(
        static function () {
            $buttons = [];
            foreach (nodes() as $node) {
                foreach ([$node['text'], $node['content-desc']] as $label) {
                    if (preg_match('/ · -?\d+ dBm$/u', $label) && findAppButton([$node], $label)) {
                        $buttons[] = $node;
                        break;
                    }
                }
            }
            ensure(count($buttons) <= 1, 'Unexpected additional BLE peripheral');
            return $buttons[0] ?? null;
        },
        'Missing connectable BLE peripheral',
        20,
    );
}

$result = workspace() . '/value';
$fixture = proc_open([PHP_BINARY, __DIR__ . '/ble-fixture.php', $result], [STDIN, ['pipe', 'w'], STDERR], $pipes);
try {
    ensure(fgets($pipes[1]) === "Ready\n", 'BLE peripheral startup failed');
    waitText('BLE: Ready', 'ble');
    tapNode(appButton('Scan BLE'));
    waitText('BLE: Found 1', 'ble');
    tapNode(peripheralButton());
    waitText('Connected: SurfaceProbe', 'ble');
    tapNode(appButton('Test fixture only'));
    waitText('BLE: Verified', 'ble');
    ensure(file_get_contents($result) === "\x00\x7f\x80\xff", 'Wrong characteristic value');
    tapNode(appButton('Disconnect'));
    waitText('BLE: disconnected', 'ble');
    $crashes = adb('logcat', '-b', 'crash', '-d');
    ensure(!str_contains($crashes, PACKAGE), 'BLE test application crashed');
    writeJson(ARTIFACTS . '/result.json', [
        'installed' => $installed,
        'apkSha256' => hash_file('sha256', $argv[3]),
        'device' => deviceShell('getprop', 'ro.build.fingerprint'),
        'testSha256' => hash_file('sha256', __FILE__),
        'peripheral' => hash_file('sha256', __DIR__ . '/ble-fixture.php'),
        'received' => bin2hex(file_get_contents($result)),
        'disconnected' => hash_file('sha256', ARTIFACTS . '/ble.png'),
    ]);
    echo "Android BLE discovery, GAP name, binary write/read and disconnect passed\n";
} finally {
    stopTest($fixture);
}
