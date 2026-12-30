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

// Android 15 can notify Window Extensions before a new, previously absent
// global setting becomes visible to its observer. An existing empty value is
// also interpreted as "no override" by RawFoldingFeatureProducer. Exercise
// actual changes of geometry without deleting that key between transitions.
function clearGeometry(bool $empty): void
{
    if ($empty) {
        deviceShell('settings', 'put', 'global', 'display_features', "''");
    } else {
        deviceShell('settings', 'delete', 'global', 'display_features');
    }
    $actual = deviceShell('settings', 'get', 'global', 'display_features');
    ensure($actual === ($empty ? '' : 'null'), 'Hinge not cleared');
}

function windowTest(bool $empty): void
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
    // Alternate between the original and idle states. Never retry a missing
    // transition: retain the first failure with the callback and frame trace.
    $cycles = [];
    foreach ([0, 0, 250, 1000, 2000, 5000] as $index => $idleMs) {
        if ($idleMs) {
            usleep($idleMs * 1000);
        }
        $start = hrtime(true);
        $display = openHinge();
        $splitMs = (hrtime(true) - $start) / 1e6;
        $start = hrtime(true);
        clearGeometry($empty);
        // The centre of the Protect button is in the gap when split.
        button(1, 'Protect');
        $singleMs = (hrtime(true) - $start) / 1e6;
        $cycles[] = compact('index', 'idleMs', 'display', 'splitMs', 'singleMs');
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
        $failure = ['status' => 'FAIL'];
        try {
            $failure['setting'] = deviceShell('settings', 'get', 'global', 'display_features');
            $failure['uptime'] = deviceShell('cat', '/proc/uptime');
            $failure['pid'] = deviceShell('pidof', PACKAGE);
        } catch (RuntimeException $diagnostic) {
            fwrite(STDERR, 'Diagnostic state failed: ' . $diagnostic->getMessage() . "\n");
        }
        writeJson(ARTIFACTS . ($same ? '/hinge-unchanged.json' : '/hinge-unreadable.json'), $failure);
        // Keep the original timeout. Record whether a separate input or a second
        // geometry notification makes an already-delivered feature visible.
        // A stale two-pane view can hide the centre of the button.
        capture('before-input');
        try {
            tap(...button(0, 'Dim'));
        } catch (RuntimeException $diagnostic) {
            fwrite(STDERR, 'Diagnostic input failed: ' . $diagnostic->getMessage() . "\n");
        }
        usleep(1000000);
        capture('after-input');
        deviceShell('settings', 'put', 'global', 'display_features', 'hinge-[524,0,556,2400]-flat');
        usleep(1500000);
        capture('after-second-hinge');
        deviceShell('wm', 'user-rotation', 'lock', '1');
        usleep(1500000);
        deviceShell('wm', 'user-rotation', 'lock', '0');
        usleep(2000000);
        capture('after-rotation');
        throw $error;
    }
    ensure($display[0] > 550, 'Detail crossed hinge');
    return $display;
}

adb('install', '-r', $apk);
$ime = 'show_ime_with_hard_keyboard';
$original = deviceShell('settings', 'get', 'secure', $ime);
$features = deviceShell('settings', 'get', 'global', 'display_features');
$flat = is_file(__DIR__ . '/../scripts/fold-control/start-flat');
$empty = is_file(__DIR__ . '/../scripts/fold-control/start-empty');
ensure(!$flat || !$empty, 'Choose only one initial state');
try {
    if ($flat || $empty) {
        ensure(
            $serial === 'emulator-5560'
            && $port === '5038'
            && $features === 'null'
            && deviceShell('getprop', 'ro.kernel.qemu') === '1',
            'Expected a fresh emulator',
        );
        $start = $empty ? '' : 'fold-[540,0,540,2400]-flat';
        deviceShell('settings', 'put', 'global', 'display_features', $empty ? "''" : $start);
        ensure(deviceShell('settings', 'get', 'global', 'display_features') === $start, 'Missing initial fold');
    }
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    if ($flat || $empty) {
        $pid = deviceShell('pidof', PACKAGE);
        ensure(ctype_digit($pid), 'Missing initial process');
        writeJson(ARTIFACTS . '/start.json', compact('start', 'pid'));
        if ($example === 'adaptive') {
            if ($flat) {
                locate('fold', 'initial-fold');
            } else {
                locate('compact', 'initial-empty', absent: ['fold', 'hinge', 'halfopened']);
            }
        }
    }
    if ($example === 'window') {
        windowTest($empty);
        return;
    }
    locate('compact');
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
    clearGeometry($empty);
    locate('compact', 'unfolded', absent: ['fold', 'hinge', 'halfopened']);
} finally {
    if (isset($pid)) {
        try {
            $endPid = deviceShell('pidof', PACKAGE);
            writeJson(ARTIFACTS . '/start.json', compact('start', 'pid', 'endPid'));
        } catch (RuntimeException $diagnostic) {
            fwrite(STDERR, 'Process check failed: ' . $diagnostic->getMessage() . "\n");
        }
    }
    foreach ([
        ['global', 'display_features', $features],
        ['secure', $ime,               $original],
    ] as [$scope, $key, $value]) {
        deviceShell('settings', ...$value === 'null' ? ['delete', $scope, $key] : ['put', $scope, $key, $value]);
    }
    if ($empty) {
        ensure(deviceShell('settings', 'get', 'global', 'display_features') === 'null', 'Initial state not restored');
    }
    deviceShell('wm', 'user-rotation', 'free');
    deviceShell('am', 'force-stop', PACKAGE);
    file_put_contents(ARTIFACTS . '/logcat.txt', adb('logcat', '-d', '-s', 'SurfacePHP', 'AndroidRuntime'));
}
