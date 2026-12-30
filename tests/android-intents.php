<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
require __DIR__ . '/calendar-window.php';
[, $serial, $port, $apk] = $argv;
ensure(
    $serial === 'emulator-5560' && $port === '5038' && getenv('SURFACE_ANDROID_EPHEMERAL') === '1',
    'Expected disposable emulator',
);
android('dev.surfacephp.intents', ROOT . '/.surface/android/intents-test', $serial, $port);
function intentOrigin(): int
{
    deviceShell('am', 'start', '-S', '-W', '-n', ACTIVITY);
    locate('Ready');
    sleep(1);
    return locate('Ready')[1] + 106;
}

adb('install', '-r', $apk);
deviceShell('pm', 'grant', PACKAGE, 'android.permission.POST_NOTIFICATIONS');
$sample = ARTIFACTS . '/sample.png';
run(['magick', '-size', '256x128', 'xc:#00cc88', $sample]);
adb('push', $sample, '/sdcard/DCIM/sample.png');
until(
    function () {
        deviceShell(
            'am',
            'broadcast',
            '-a',
            'android.intent.action.MEDIA_SCANNER_SCAN_FILE',
            '-d',
            'file:///sdcard/DCIM/sample.png',
        );
        sleep(1);
        return str_contains(
            deviceShell(
                'content',
                'query',
                '--uri',
                'content://media/external/images/media',
                '--projection',
                '_display_name',
            ),
            'sample.png',
        );
    },
    'MediaStore did not index sample',
    15,
);
$origin = intentOrigin();
tap(300, $origin + (5 * 127));
sleep(2);
capture('microphone');
pressKey('4');
sleep(1);
locate('not-allowed');
tap(300, $origin + (4 * 127));
sleep(3);
capture('chooser');
pressKey('4');
locate('Cancelled');
for ($attempt = 0; $attempt < 4; ++$attempt) {
    tap(300, $origin + (4 * 127));
    sleep(3);
    $image = capture('selection');
    $pixels = output(['magick', $image, '-depth', '8', 'rgb:-']);
    $points = [];
    for ($i = 0; $i < strlen($pixels); $i += 3) {
        if (
            ord($pixels[$i]) < 20
            && ($g = ord($pixels[$i + 1])) > 185
            && $g < 220
            && ($b = ord($pixels[$i + 2])) > 115
            && $b < 155
        ) {
            $points[] = intdiv($i, 3);
        }
    }
    if (count($points) > 1000) {
        break;
    }
    pressKey('4');
    sleep(1);
}
ensure(count($points) > 1000, 'Sample image missing');
$point = $points[intdiv(count($points), 2)];
$width = getimagesize($image)[0];
tap($point % $width, intdiv($point, $width));
locate('Verified');
ensure(str_contains(textOf(screen('dimensions')), '64x32'), 'Wrong image size');
foreach ([[0, 'Picker'], [1, 'Contact'], [3, 'Setup'], [3, 'Agenda'], [2, 'Event']] as [$index, $label]) {
    $origin = intentOrigin();
    if (!$index) {
        $services = textOf(screen('services'));
        ensure(str_contains($services, 'Push') && str_contains($services, 'Speech'), $services);
    }
    tap(300, $origin + ($index * 127));
    $focus = until(
        function () {
            $window = focus();
            return str_contains($window, 'Window{')
            && !str_contains($window, PACKAGE)
            && !str_contains($window, 'permissioncontroller')
                ? $window
                : null;
        },
        "$label handler",
        10,
    );
    sleep(1);
    if ($label === 'Event') {
        // An offline calendar may immediately transfer focus to the account
        // prompt. Match the actual window on both sides of every capture.
        // Never send another INSERT or proceed through the sign-in UI.
        $report = [
            'first' => calendarWindow($focus),
            'driverSha256' => hash_file('sha256', __FILE__),
            'parserSha256' => hash_file('sha256', __DIR__ . '/calendar-window.php'),
            'samples' => [],
        ];
        $outcome = until(
            static function () use (&$report) {
                $before = calendarWindow(focus());
                $path = capture('Event-' . count($report['samples']));
                $after = calendarWindow(focus());
                $text = textOf(words($path));
                $result = calendarOutcome($before, $after, $text);
                $report['samples'][] = compact('before', 'after', 'result')
                + [
                    'title' => str_contains($text, 'Surface Meeting'),
                    'empty' => str_contains($text, 'No calendars'),
                    'sha256' => hash_file('sha256', $path),
                ];
                writeJson(ARTIFACTS . '/calendar.json', $report);
                if ($result) {
                    ensure(copy($path, ARTIFACTS . '/Event-result.png'), 'Missing final calendar frame');
                }
                return $result;
            },
            'Stable calendar handler',
            15,
        );
        echo "Calendar hand-off: $outcome\n";
        if ($outcome === 'account-required') {
            pressKey('4');
        }
        continue;
    }
    $text = textOf(screen("$label-result"));
    ensure(
        str_contains(strtolower($focus), $index < 2 ? 'contacts' : 'calendar')
        || !$index && str_contains($text, 'Choose a contact'),
        $focus,
    );
    if ($label === 'Picker') {
        pressKey('4');
        locate('Cancelled');
    } elseif ($label === 'Contact') {
        ensure(
            str_contains($text, 'Surface')
            && str_contains($text, 'Probe')
            && str_contains(str_replace('-', '', $text), '5550100'),
            $text,
        );
        if (str_contains($focus, 'ContactsEditorlite')) {
            tap(975, 1236);
            locate('Saved');
            tap(300, intentOrigin());
            sleep(2);
            tap(350, locate('Probe')[1]);
            sleep(1);
            $selected = textOf(screen('selected'));
            ensure(
                str_contains($selected, 'Surface Probe') && str_contains(str_replace('-', '', $selected), '5550100'),
                $selected,
            );
        }
    } elseif ($label === 'Setup' && str_contains($focus, 'WhatsNewFullScreen')) {
        tap(1005, 2250);
        locate('Schedule');
        for ($i = 0; $i < 3; ++$i) {
            tap(540, 2175);
            sleep(2);
            if (!str_contains(textOf(screen('intro')), 'Schedule View')) {
                break;
            }
        }
    } elseif ($label === 'Agenda') {
        ensure(str_contains($text, 'Jun') && str_contains($text, '2030'), $text);
    }
}
