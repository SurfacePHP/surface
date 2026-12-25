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
function tapBlue(int $index): void
{
    $path = ARTIFACTS . '/ble.png';
    $width = getimagesize($path)[0];
    $bands = bands($path, intdiv($width, 13), 22, fn($r, $g, $b) => $b > 200 && $r < 90 && $g < 160);
    ensure(isset($bands[$index]), "Missing button $index");
    [$y, $height] = $bands[$index];
    tap($width / 2, $y + (($height - 1) / 2));
}

$result = workspace() . '/value';
$fixture = proc_open([PHP_BINARY, __DIR__ . '/ble-fixture.php', $result], [STDIN, ['pipe', 'w'], STDERR], $pipes);
try {
    ensure(fgets($pipes[1]) === "Ready\n", 'BLE peripheral startup failed');
    foreach (['BLE: Ready' => 2, 'BLE: Found 1' => 5, 'Connected: SurfaceProbe' => 6] as $label => $index) {
        waitText($label, 'ble');
        tapBlue($index);
    }
    waitText('BLE: Verified', 'ble');
    ensure(file_get_contents($result) === "\x00\x7f\x80\xff", 'Wrong characteristic value');
    tapBlue(4);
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
