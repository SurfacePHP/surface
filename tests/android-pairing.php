<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038'
    && getenv('SURFACE_PAIRING_WORK'),
    'Use tests/android-pairing-suite.php',
);
$work = getenv('SURFACE_PAIRING_WORK');
$entry = "$work/preview/app.php";
$method = getenv('SURFACE_PAIRING_METHOD');
androidArgs('dev.surfacephp.go', 'pairing');
$go = PACKAGE === 'dev.surfacephp.go';
adb('reverse', 'tcp:8765', 'tcp:' . ($method === 'protocol' ? getenv('SURFACE_PROTOCOL_TEST_PORT') : '8765'));
if ($method === 'qr') {
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.CAMERA');
}
launch();
$manual = appButton('Enter server manually');
capture('initial');
if ($method === 'qr') {
    tapNode(appButton('Scan QR code'));
    if (!$go) {
        waitText('Confirm connection', 'confirmation');
        tapNode(appButton('Connect'));
    }
} else {
    tapNode($manual);
    waitText('Pairing token', 'input', ['token', 100]);
    usleep(400000);
    $token = trim(file_get_contents("$work/token"));
    foreach (str_split($token) as $char) {
        deviceShell('input', 'text', $char);
        usleep(50000);
    }
    pressKey('4');
    usleep(800000);
    tapNode(appButton('Connect'));
}
if ($method === 'protocol') {
    waitText('Incompatible preview protocol', 'mismatch');
    waitText('Update Surface Go', 'upgrade');
    echo "Incompatible server version diagnosed\n";
    exit();
}
if (PACKAGE === 'dev.surfacephp.external') {
    waitText('External plugin', 'connected');
    tapNode(appButton('Send ping'));
    waitText('Pong 1', 'pong');
    tapNode(appButton('Unknown method'));
    waitText('Preview operation denied', 'denied');
    tapNode(appButton('Send ping'));
    waitText('Pong 2', 'retried');
    waitText('Home', 'return', 'Home');
    appButton('Enter server manually');
    capture('returned');
    echo "Third-party preview route, allowlist rejection, retry and disconnect passed\n";
    exit();
}
waitText('Paired counter', 'paired');
waitText('Android verified', 'connected');
waitText('Missing plugin: rebuild', 'diagnostic');
waitText('Count: 0', 'ready', ['Count:', 120]);
waitText('Count: 1', 'incremented');
echo "Pairing, installed and missing plugin responses, interaction passed\n";
$source = file_get_contents($entry);
file_put_contents($entry, str_replace('Paired counter', 'Updated counter', $source));
waitText('Updated counter', 'updated');
waitText('Count: 1', 'preserved');
adb('reverse', '--remove', 'tcp:8765');
try {
    waitText('Reconnecting', 'offline');
    file_put_contents($entry, str_replace('Paired counter', 'Recovered counter', $source));
} finally {
    adb('reverse', 'tcp:8765', 'tcp:8765');
}
waitText('Recovered counter', 'restored');
waitText('Count: 1', 'recovered-state');
waitText('Worker ready', 'worker');
$pid = (int) file_get_contents("$work/preview/worker.tmp");
ensure(
    $pid > 1
    && posix_getppid() !== $pid
    && str_contains(file_get_contents("/proc/$pid/cmdline"), $entry)
    && preg_match('/^PPid:\s*' . (int) getenv('SURFACE_PREVIEW_PID') . '$/m', file_get_contents("/proc/$pid/status")),
    'Unexpected worker process',
);
touch("$work/preview/restart.tmp");
ensure(posix_kill($pid, SIGTERM), 'Cannot stop disposable worker');
waitText('Worker restarted', 'restarted');
ensure((int) file_get_contents("$work/preview/worker.tmp") !== $pid, 'Worker not replaced');
waitText('Android verified', 'plugin-again');
waitText('Count: 1', 'worker-state', ['Count:', 120]);
waitText('Count: 2', 'interactive');
waitText('Home', 'return', 'Home');
appButton('Enter server manually');
capture('returned');
echo "Reload, transport interruption and worker restart retained state; Home restored\n";
