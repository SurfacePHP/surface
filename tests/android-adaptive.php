<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
[, $port, $serial, $apk, $example] = $argv;
android("dev.surfacephp.$example", ROOT . "/.surface/android/$example-test", $serial, $port);

function button(int $index, string $label): array
{
    return until(
        function () use ($index, $label) {
            $path = capture($label);
            $width = getimagesize($path)[0];
            $x = intdiv($width, 2);
            $buttons = bands($path, $x, 30, fn($r, $g, $b) => $b > ($r + 100));
            if (!isset($buttons[$index])) {
                return null;
            }
            [$top, $height] = $buttons[$index];
            $crop = $x . 'x' . ($height - 10) . '+' . intdiv($width, 18) . '+' . ($top + 5);
            $line = ARTIFACTS . '/button.pgm';
            run(['magick', $path, '-crop', $crop, '+repage', '-colorspace', 'Gray', '-negate', '-depth', '8', $line]);
            return stripos(textOf(words($line, 7)), $label) !== false ? [$x, $top + intdiv($height, 2)] : null;
        },
        "Missing button $label",
        12,
        300000,
    );
}

function windowProtection(string $windows): ?bool
{
    foreach (preg_split('/^\s*Window #\d+ /m', $windows) as $window) {
        if (!str_contains(explode("\n", $window, 2)[0], ACTIVITY . '}')) {
            continue;
        }
        if (preg_match('/^\s*fl=(.*)$/m', $window, $flags)) {
            return (bool) preg_match('/\bSECURE\b/', $flags[1]);
        }
    }
    return null;
}

function waitForProtection(bool $enabled): void
{
    until(
        static fn() => windowProtection(deviceShell('dumpsys', 'window', 'windows')) === $enabled,
        $enabled ? 'Set FLAG_SECURE' : 'Clear FLAG_SECURE',
        10,
    );
}

// On Android 15 a fresh insertion can miss the first Window Extensions
// callback even in a plain Java Activity. Keep an empty override (no fold)
// throughout the test and observe each change exactly once.
function clearGeometry(): void
{
    deviceShell('settings', 'put', 'global', 'display_features', "''");
    ensure(deviceShell('settings', 'get', 'global', 'display_features') === '', 'Hinge not cleared');
}

function windowTest(string $pid): void
{
    locate('Ready', 'initial');
    tap(...button(0, 'Dim'));
    button(0, 'Restore');
    locate('Applied', 'dimmed');
    $windows = deviceShell('dumpsys', 'window', 'windows');
    file_put_contents(ARTIFACTS . '/dimmed.txt', $windows);
    ensure((bool) preg_match('/(?:sbrt|screenBrightness)=0\.3/', $windows), 'Brightness unchanged');
    tap(...button(0, 'Restore'));
    button(0, 'Dim');
    $protect = button(1, 'Protect');
    tap(...$protect);
    waitForProtection(true);
    tap(...$protect);
    waitForProtection(false);
    button(1, 'Protect');
    $cycles = [];
    foreach ([0, 0, 250, 1000, 2000, 5000] as $index => $idleMs) {
        if ($idleMs) {
            usleep($idleMs * 1000);
        }
        $start = hrtime(true);
        $display = openHinge();
        $splitMs = (hrtime(true) - $start) / 1e6;
        $start = hrtime(true);
        clearGeometry();
        // The centre of the Protect button is in the gap when split.
        button(1, 'Protect');
        $singleMs = (hrtime(true) - $start) / 1e6;
        ensure(deviceShell('pidof', PACKAGE) === $pid, 'Process changed during fold');
        $cycles[] = compact('index', 'idleMs', 'display', 'splitMs', 'singleMs', 'pid');
        writeJson(ARTIFACTS . '/cycles.json', $cycles);
    }
    tap(...button(2, 'Mini'));
    until(
        function () {
            $activities = deviceShell('dumpsys', 'activity', 'activities');
            file_put_contents(ARTIFACTS . '/activities.txt', $activities);
            return array_any(
                preg_split('/\n\s*\* Task\{/', $activities),
                fn($task) => str_contains(explode("\n", $task)[0], 'mode=pinned') && str_contains($task, PACKAGE),
            );
        },
        'Window did not enter PiP',
        12,
    );
    capture('pip');
}

function openHinge(): array
{
    $hinge = 'hinge-[530,0,550,2400]-flat';
    deviceShell('settings', 'put', 'global', 'display_features', $hinge);
    ensure(deviceShell('settings', 'get', 'global', 'display_features') === $hinge, 'Hinge setting missing');
    try {
        $display = locate('Display', 'panes');
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Timed out: Missing Display') {
            throw $error;
        }
        $same = hash_file('sha256', ARTIFACTS . '/Protect.png') === hash_file('sha256', ARTIFACTS . '/panes.png');
        writeJson(ARTIFACTS . ($same ? '/hinge-unchanged.json' : '/hinge-unreadable.json'), ['status' => 'FAIL']);
        throw $error;
    }
    ensure($display[0] > 550, 'Detail crossed hinge');
    return $display;
}

ensure(
    in_array($example, ['adaptive', 'window'], true)
    && $serial === 'emulator-5560'
    && $port === '5038'
    && getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && deviceShell('getprop', 'ro.kernel.qemu') === '1'
    && deviceShell('settings', 'get', 'global', 'display_features') === 'null'
    && !preg_match('/^display_features=/m', deviceShell('settings', 'list', 'global')),
    'Use a fresh disposable emulator with no display override',
);
adb('install', '-r', $apk);
$ime = 'show_ime_with_hard_keyboard';
$original = deviceShell('settings', 'get', 'secure', $ime);
try {
    clearGeometry();
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    $pid = deviceShell('pidof', PACKAGE);
    ensure(ctype_digit($pid), 'Missing app process');
    writeJson(ARTIFACTS . '/start.json', ['start' => '', 'pid' => $pid]);
    if ($example === 'window') {
        windowTest($pid);
        return;
    }
    locate('compact', 'initial-empty', absent: ['fold', 'hinge', 'halfopened']);
    locate('Portrait', 'portrait');
    foreach ([
        [2, 'awake',     'sleep'],
        [3, 'immersive', 'restore'],
    ] as [$i, $on, $off]) {
        tap(...button($i, $on));
        tap(...button($i, $off));
        button($i, $on);
    }
    [$x, $first] = button(0, 'increment');
    $second = button(1, 'keyboard')[1];
    deviceShell('settings', 'put', 'secure', $ime, '1');
    tap($x, ($first + $second) / 2);
    locate('Typing');
    tap(...button(1, 'keyboard'));
    button(3, 'immersive');
    deviceShell('wm', 'user-rotation', 'lock', '1');
    locate('Landscape');
    [$x, $y] = button(0, 'increment');
    tap($x * 1.85, $y);
    locate('1', 'scaled-tap');
    deviceShell('wm', 'user-rotation', 'lock', '0');
    locate('Portrait', 'upright');
    deviceShell('settings', 'put', 'global', 'display_features', 'hinge-[530,0,550,2400]-flat');
    locate('hinge');
    deviceShell('settings', 'put', 'global', 'display_features', 'fold-[540,0,540,2400]-half-opened');
    locate('halfOpened', 'fold');
    clearGeometry();
    locate('compact', 'unfolded', absent: ['fold', 'hinge', 'halfopened']);
} finally {
    try {
        deviceShell('settings', 'delete', 'global', 'display_features');
        $restored =
            deviceShell('settings', 'get', 'global', 'display_features') === 'null'
            && !preg_match('/^display_features=/m', deviceShell('settings', 'list', 'global'));
        ensure($restored, 'Display override was not removed');
        if (isset($pid)) {
            $endPid = deviceShell('pidof', PACKAGE);
            writeJson(ARTIFACTS . '/start.json', [
                'start' => '',
                'pid' => $pid,
                'endPid' => $endPid,
                'restored' => true,
            ]);
            ensure($endPid === $pid, 'Process changed during the test');
        }
    } finally {
        deviceShell(
            'settings',
            ...$original === 'null' ? ['delete', 'secure', $ime] : ['put', 'secure', $ime, $original],
        );
        deviceShell('wm', 'user-rotation', 'free');
        deviceShell('am', 'force-stop', PACKAGE);
        file_put_contents(ARTIFACTS . '/logcat.txt', adb('logcat', '-d', '-s', 'SurfacePHP', 'AndroidRuntime'));
    }
}
