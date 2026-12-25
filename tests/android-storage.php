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
android('dev.surfacephp.teststorage', dirname($argv[1]) . '/storage-test');
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Use a test emulator');
adb('install', $argv[1]);
foreach ([
    'Create' => 'Created',
    'Reset' => 'Reset recovered',
    'Remove' => 'Removed',
    'Absent' => 'Isolated',
] as $action => $expected) {
    launch();
    tapNode(appButton($action));
    until(
        static function () use ($expected, $action) {
            $labels = array_column(array_filter(nodes(), static fn($n) => $n['package'] === PACKAGE), 'text');
            if (in_array($expected, $labels, true)) {
                capture($action);
                return true;
            }
            return false;
        },
        $expected,
        20,
    );
    echo "$action: $expected\n";
}
