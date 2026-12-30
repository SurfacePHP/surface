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
        static function () use ($label) {
            $window = focus();
            if ($label === 'Event' || $label === 'Agenda') {
                return calendarWindow($window) !== null ? $window : null;
            }
            if ($label === 'Contact') {
                return contactWindow($window) !== null ? $window : null;
            }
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
        if (in_array($outcome, ['account-required', 'account-unreachable'], true)) {
            pressKey('4');
        }
        continue;
    }
    if ($label === 'Contact' || $label === 'Agenda') {
        // A new window can have focus while the app still displays Pending.
        // Sample the same hand-off until its actual content has been painted.
        $parse = $label === 'Contact' ? contactWindow(...) : calendarWindow(...);
        $history = [];
        $focus = until(
            static function () use ($label, $parse, &$history) {
                $before = $parse(focus());
                $path = capture($label . '-' . count($history));
                $after = $parse(focus());
                ensure(array_slice(getimagesize($path), 0, 2) === [1080, 2400], 'Unexpected intent display');
                $text = intentText($label, words($path));
                $ready = intentReady($label, $before, $after, $text);
                $history[] = compact('before', 'after', 'ready') + ['sha256' => hash_file('sha256', $path)];
                writeJson(ARTIFACTS . "/$label.json", $history);
                if (!$ready) {
                    return null;
                }
                ensure(copy($path, ARTIFACTS . "/$label-result.png"), 'Missing intent frame');
                return $before;
            },
            "Stable $label handler and contents",
            15,
        );
        if ($label === 'Contact') {
            ensure(str_contains($focus, 'ContactsEditorlite'), 'Expected the disposable Android contact editor');
            tap(975, 1236);
            locate('Saved');
            tap(300, intentOrigin());
            sleep(2);
            tap(350, locate('Probe')[1]);
            until(
                static function () {
                    $selected = textOf(screen('selected'));
                    $matches = preg_match('/\bSurface Probe 555-?0100\b/', $selected) === 1;
                    return $matches && !str_contains($selected, 'Pending');
                },
                'Saved contact returned to the PHP app',
                15,
            );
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
    }
}
