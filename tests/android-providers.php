<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
ensure(getenv('SURFACE_ANDROID_EPHEMERAL') === '1', 'Requires disposable emulator');
android('dev.surfacephp.intents', dirname($argv[2]) . '/provider-test');
function provider(int $index): void
{
    deviceShell('am', 'start', '-S', '-W', '-n', ACTIVITY);
    locate('Ready', 'home');
    sleep(1);
    tap(300, locate('Ready', 'home')[1] + 106 + ($index * 127));
    sleep(2);
}

foreach (array_slice($argv, 1) as $apk) {
    adb('install', '-g', $apk);
}
deviceShell('settings', 'put', 'secure', 'voice_recognition_service', 'dev.surfacephp.fixture/.TestSpeech');
deviceShell('am', 'start', '-W', '-n', 'dev.surfacephp.fixture/.LocalCalendar');
provider(5);
locate('Transcribed', 'speech');
deviceShell('pm', 'disable-user', '--user', '0', 'com.google.android.calendar');
provider(2);
locate('Meeting', 'editor');
pressKey('4');
locate('Ready', 'closed');
$before = (int) deviceShell('date', '+%s');
provider(2);
tap(...locate('Save'));
locate('Saved', 'confirmed');
deviceShell('am', 'start', '-W', '-n', 'dev.surfacephp.fixture/.LocalCalendar', '--ez', 'verify', 'true');
$match = until(
    static function () {
        $log = deviceShell('logcat', '-d', '-s', 'SurfaceFixture:I', 'AndroidRuntime:E');
        return preg_match('/saved (\d+) (\d+)/', $log, $row) ? $row : null;
    },
    'One saved Surface Meeting in the local calendar',
    8,
);
$start = (int) $match[1];
$end = (int) $match[2];
$after = (int) deviceShell('date', '+%s');
ensure(
    (($before + 3600) * 1000) <= $start && $start <= (($after + 3600) * 1000) && ($end - $start) === 1800000,
    'Incorrect calendar event',
);
$frames = [];
foreach (['editor', 'closed', 'Save', 'confirmed'] as $name) {
    $frames[$name] = hash_file('sha256', ARTIFACTS . "/$name.png");
}
writeJson(
    ARTIFACTS . '/calendar.json',
    compact('before', 'after', 'start', 'end', 'frames')
    + [
        'driverSha256' => hash_file('sha256', __FILE__),
    ],
);
echo "Speech recognition and Calendar INSERT passed\n";
