<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
require __DIR__ . '/android-keyboard.php';

ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038'
    && getenv('SURFACE_ANDROID_TEST_WORK'),
    'Use a disposable AVD',
);
android('dev.surfacephp.features', dirname($argv[1]) . '/features-test');
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Requires an emulator');
adb('install', '-g', $argv[2]);
adb('install', $argv[1]);
deviceShell('settings', 'put', 'secure', 'voice_recognition_service', 'dev.surfacephp.fixture/.TestSpeech');
deviceShell('settings', 'put', 'secure', 'show_ime_with_hard_keyboard', '0');
preg_match('/(\d+)$/', deviceShell('wm', 'density'), $density);
define('SCALE', $density[1] / 160);

function press(string $button): int
{
    $node = appButton($button);
    tapNode($node);
    preg_match_all('/\d+/', $node['bounds'], $coords);
    return (int) $coords[0][3];
}

function observations(?string $section = null): array
{
    $log = adb('logcat', '-d', '-v', 'raw', '-s', 'SurfacePHP:E', 'SurfaceFixture:I', 'AndroidRuntime:E');
    if ($section !== null) {
        file_put_contents(ARTIFACTS . "/$section.log", $log);
    }
    preg_match_all('/FEATURE (\[.+\])$/m', $log, $lines);
    $values = [];
    foreach ($lines[1] as $line) {
        [$name, $value, $error] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $values[$name][] = [$value, $error];
    }
    return $values;
}

function observed(string $name, int $n = 1, ?string $expectedError = null): mixed
{
    [$value, $error] = until(static fn() => observations()[$name][$n - 1] ?? null, "$name ($n)", 8);
    if ($expectedError === null) {
        ensure($error === null, "Unexpected $name error: $error");
    } else {
        ensure(
            is_string($error) && $error !== '' && str_contains($error, $expectedError) && $value === null,
            "$name error mismatch",
        );
    }
    return $value;
}

function inspectEditors(): void
{
    $write = press('Write');
    $pid = deviceShell('pidof', PACKAGE);
    ensure(
        observed('editor') === 'Changed'
        && observed('rich')['content'][0]['content'][0]['text'] === 'Inserted'
        && trim(observed('terminal')) === 'Written',
        'Initial ref writes',
    );
    $image = capture('editors');
    // UIAutomator can briefly have no hierarchy while Android moves focus.
    $tree = until(static fn() => nodes(), 'Editor hierarchy', 8);
    writeJson(ARTIFACTS . '/editors.json', $tree);
    $isInput = static fn($node) => (
        $node['package'] === PACKAGE
        && $node['focusable'] === 'true'
        && $node['class'] === 'android.widget.EditText'
    );
    $inputs = array_values(array_filter($tree, $isInput));
    ensure(count($inputs) === 3, 'Expected three text input connections, got ' . count($inputs));
    $inspect = findAppButton($tree, 'Inspect');
    $focus = findAppButton($tree, 'Focus');
    ensure($inspect !== null && $focus !== null, 'Inspect and Focus controls');
    $size = observed('term-size');
    ensure($size['cols'] > 10 && $size['rows'] >= 3, 'Terminal dimensions');
    $keyboard = [];
    foreach (['alpha', 'bravo', 'charlie'] as $i => $word) {
        if ($i === 2) {
            // NSH's terminal uses a hidden input. Focus it through its component ref.
            tapNode($focus);
            ensure(observed('focused') === null, 'Terminal focus ref');
        } else {
            tap(160 * SCALE, $write + ((24 + ($i * 104)) * SCALE));
        }
        // The caret keeps UIAutomator from becoming idle. Verify the IME
        // connection and each component's actual input event instead.
        $samples = [];
        $keyboard[] = until(
            static function () use ($i, $keyboard, &$samples) {
                $ids = keyboardConnections(deviceShell('dumpsys', 'input_method'));
                $samples[] = $ids;
                writeJson(ARTIFACTS . "/focus-$i.json", $samples);
                return nextKeyboardConnection($ids, $keyboard);
            },
            "Keyboard connection $i",
            6,
        );
        deviceShell('input', 'text', $word);
        until(
            static function () use ($i, $word) {
                $events = observations();
                return match ($i) {
                    0 => isset($events['code-change']) && end($events['code-change'])[0]['value'] === "Changed$word",
                    1 => count($events['rich-change'] ?? []) >= (strlen($word) + 1),
                    2 => implode('', array_column(array_column($events['term-input'] ?? [], 0), 'data')) === $word,
                };
            },
            "Keyboard input $i",
            6,
        );
    }
    capture('typed');
    tapNode($inspect);
    $editor = observed('read-code');
    $rich = observed('read-rich')['content'][0]['content'][0]['text'];
    ensure($editor === 'Changedalpha' && $rich === 'Insertedbravo', 'Typed values');
    $reset = trim(observed('reset'));
    $rewritten = trim(observed('rewritten'));
    ensure($reset === '' && $rewritten === 'After reset', 'Terminal reset');
    $all = observations();
    $revision = end($all['rich-change'])[0]['change']['revision'];
    ensure(
        end($all['code-change'])[0]['value'] === 'Changedalpha' && is_int($revision) && $revision > 1,
        'Editor change callbacks',
    );
    $terminal = implode('', array_column(array_column($all['term-input'] ?? [], 0), 'data'));
    ensure($terminal === 'charlie', 'Terminal data');
    $endPid = deviceShell('pidof', PACKAGE);
    ensure(preg_match('/^[1-9]\d*$/D', $pid) && $pid === $endPid, 'Process changed during keyboard input');
    $diffTop = (int) round($write + (320 * SCALE));
    writeJson(ARTIFACTS . '/input.json', compact(
        'pid',
        'endPid',
        'editor',
        'rich',
        'terminal',
        'reset',
        'rewritten',
        'revision',
        'diffTop',
        'keyboard',
    ));
    $pixels = output([
        'magick',
        $image,
        '-crop',
        '100%x' . round(110 * SCALE) . '+0+' . $diffTop,
        '+repage',
        '-depth',
        '8',
        'rgb:-',
    ]);
    $colors = [substr_count($pixels, hex2bin('dc2626')), substr_count($pixels, hex2bin('16a34a'))];
    writeJson(ARTIFACTS . '/diff.json', $colors);
    ensure(min($colors) > 25, 'Painted diff marks');
    capture('inspected');
}

function chartHeights(string $image, int $origin): array
{
    $bars = [];
    foreach ([76, 204, 332] as $x) {
        $line = bands(
            $image,
            (int) round($x * SCALE),
            10,
            static fn($r, $g, $b) => $r < 65 && $g >= 110 && $g <= 145 && $b >= 235,
        );
        $bars[] =
            array_find($line, static fn($band) => $band[0] >= ($origin - 3) && $band[0] < ($origin + (128 * SCALE)))[1]
            ?? 0;
    }
    return $bars;
}

function inspectPlots(): void
{
    $origin = press('Plots') + (int) round(8 * SCALE);
    $pid = deviceShell('pidof', PACKAGE);
    until(static fn() => !array_any(nodes(), static fn($n) => $n['text'] === 'Inspect'), 'Plot page mounted');
    $image = capture('plots');
    writeJson(ARTIFACTS . '/plots.json', nodes());
    $bars = chartHeights($image, $origin);
    $crop = static fn($x, $y, $w, $h) => [
        'magick',
        $image,
        '-crop',
        sprintf('%dx%d+%d+%d', $w * SCALE, $h * SCALE, $x * SCALE, $origin + ($y * SCALE)),
        '+repage',
    ];
    $pixels = static fn($x, $y, $w, $h) => output([...$crop($x, $y, $w, $h), '-depth', '8', 'rgb:-']);
    $blue = static fn($rgb) => ord($rgb[2]) > 150 && ord($rgb[2]) > (ord($rgb[0]) + 65);
    $green = static fn($rgb) => ord($rgb[1]) > (ord($rgb[0]) + 30);
    $line = count(array_filter(str_split($pixels(12, 136, 384, 128), 3), $blue));
    $formula = unpack('C*', $pixels(168, 272, 76, 57));
    $contrast = max($formula) - min($formula);
    $syntax = str_split($pixels(12, 400, 370, 64), 3);
    $highlight = [count(array_filter($syntax, $blue)), count(array_filter($syntax, $green))];
    $caption = ARTIFACTS . '/caption.png';
    run([...$crop(12, 344, 198, 42), '-resize', '300%', $caption]);
    $text = textOf(words($caption, 7));
    writeJson(ARTIFACTS . '/shapes.json', compact('origin', 'bars', 'line', 'contrast', 'highlight', 'text'));
    tap(20 * SCALE, $origin + (496 * SCALE));
    capture('selected');
    $emoji = observed('emoji')['emoji'];
    ensure($emoji === '😀', 'First emoji');
    foreach ([32, 128, 64] as $i => $height) {
        ensure(abs($bars[$i] - ($height * SCALE)) <= 2, 'Bar height mismatch');
    }
    ensure(
        $line > 100 && $contrast > 185 && min($highlight) >= 5 && str_contains($text, 'Summary'),
        'Line, formula, syntax and Markdown output',
    );
    press('Plots');
    appButton('Back');
    $custom = chartHeights(capture('custom'), $origin);
    $endPid = deviceShell('pidof', PACKAGE);
    $scale = SCALE;
    writeJson(ARTIFACTS . '/custom.json', compact('pid', 'endPid', 'scale', 'origin', 'bars', 'custom', 'emoji'));
    ensure(preg_match('/^[1-9]\d*$/D', $pid) && $pid === $endPid, 'Process changed during plot update');
    foreach ([128, 64, 32] as $i => $height) {
        ensure(abs($custom[$i] - ($height * SCALE)) <= 2, 'Custom plot height mismatch');
    }
}

function inspectServices(): void
{
    press('Events');
    press('Capabilities');
    capture('events');
    writeJson(ARTIFACTS . '/events.json', nodes());
    foreach ([
        'photos' => 'unavailable',
        'access' => 'unavailable',
        'picker' => false,
        'deselect' => null,
        'push' => false,
        'token' => null,
        'speech' => true,
        'close' => null,
    ] as $key => $value) {
        ensure(observed($key) === $value, "Wrong capability: $key");
    }
    ensure(!array_key_exists('selection', observations()), 'Spurious picker selection');
    foreach (['recent', 'thumbnail', 'missing', 'picked', 'limited', 'next-photo', 'register', 'completion'] as $key) {
        observed($key, expectedError: '');
    }
    ensure(
        observed('global') == ['banner' => false, 'list' => true, 'sound' => false, 'badge' => true]
        && observed('custom') == ['banner' => true, 'list' => true, 'sound' => false, 'badge' => false]
        && observed('cleared') === observed('global'),
        'Push presentation state',
    );
    press('Press');
    observed('press', expectedError: 'unavailable');
    // This exercises the OS Intent path without a push account or network.
    pressKey('HOME');
    deviceShell(
        'am',
        'start',
        '-W',
        '-n',
        ACTIVITY,
        '-a',
        'android.intent.action.MAIN',
        '--es',
        'sample',
        'example',
        '--ei',
        'count',
        '17',
    );
    press('Press');
    $event = observed('press', 2);
    ensure(
        $event['type'] === 'press' && $event['payload']['sample'] === 'example' && $event['payload']['count'] === 17,
        'Wrong press payload',
    );
    press('Press');
    observed('press', 3, 'unavailable');
}

function inspectSpeech(string &$stage): void
{
    $stage = 'permission';
    press('Events');
    press('Listen');
    $deny = until(
        static fn() => array_find(
            nodes(),
            static fn($n) => (
                str_contains($n['package'], 'permissioncontroller')
                && basename($n['resource-id']) === 'permission_deny_button'
            ),
        ),
        'Microphone permission',
        15,
    );
    capture('deny');
    tapNode($deny);
    ensure(observed('event') == ['type' => 'end', 'error' => 'not-allowed'], 'Refused permission');
    $stage = 'provider';
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.RECORD_AUDIO');
    ensure(
        deviceShell('settings', 'get', 'secure', 'voice_recognition_service') === 'dev.surfacephp.fixture/.TestSpeech',
        'Use the silent test service',
    );
    $stage = 'partial';
    press('Pending');
    ensure(
        observed('event', 2)['type'] === 'start'
        && observed('event', 3) == ['type' => 'result', 'isFinal' => false, 'text' => 'Partial'],
        'Expected interim result',
    );
    $stage = 'stop';
    press('Stop');
    ensure(
        observed('stop') === null
        && observed('event', 4) == ['type' => 'result', 'isFinal' => true, 'text' => 'Stopped']
        && observed('event', 5) == ['type' => 'end', 'error' => null],
        'Stop should flush final transcript',
    );
    $stage = 'restart';
    press('Pending');
    ensure(observed('event', 7)['text'] === 'Partial', 'Pending session not ready');
    $stage = 'abort';
    press('Abort');
    ensure(observed('abort') === null, 'Abort');
    ensure(observed('event', 8) == ['type' => 'end', 'error' => null], 'Abort must end the pending stream');
    // Check the two pending requests in order before opening any new session.
    $stage = 'callbacks';
    until(
        static function () use (&$stage) {
            $log = adb('logcat', '-d', '-v', 'raw', '-s', 'SurfaceFixture:I');
            preg_match_all('/^Recognition (pending|stopped|cancelled|callback timeout)$/m', $log, $matches);
            $expected = ['pending', 'stopped', 'pending', 'cancelled'];
            $stage = 'callback-' . (['first', 'stop', 'second', 'cancel'][count($matches[1])] ?? 'order');
            ensure($matches[1] === array_slice($expected, 0, count($matches[1])), 'Unexpected speech callback');
            return $matches[1] === $expected;
        },
        'Speech provider callbacks',
        8,
    );
    $stage = 'expired';
    press('Expired');
    observed('expired', expectedError: 'Unknown speech session');
    $stage = 'retry';
    press('Listen');
    until(
        static fn() => array_any(
            observations()['event'],
            static fn($event) => ($event[0]['text'] ?? '') === 'Transcribed' && $event[0]['isFinal'],
        ),
        'Speech retry',
        8,
    );
    until(
        static function () {
            $events = observations()['event'];
            return end($events)[0] == ['type' => 'end', 'error' => null];
        },
        'Retry end of stream',
        6,
    );
    $stage = 'capture';
    capture('transcript');
}

$results = [];
// Keep the two synthetic component pages separate from service responses,
// logcat, the full input method dump and any system identifiers.
$pages = [
    'driverSha256' => hash_file('sha256', __FILE__),
    'keyboardSha256' => hash_file('sha256', __DIR__ . '/android-keyboard.php'),
];
foreach (['editors', 'plots', 'services', 'speech'] as $section) {
    $stage = 'launch';
    try {
        adb('logcat', '-c');
        launch();
        if ($section === 'speech') {
            inspectSpeech($stage);
        } else {
            ('inspect' . ucfirst($section))();
        }
        $results[$section] = ['status' => 'PASS'];
    } catch (Throwable $e) {
        $results[$section] = ['status' => 'FAIL', 'reason' => $e->getMessage()];
        // Preserve the first failure even if the device goes away during capture.
        writeJson(ARTIFACTS . '/observations.json', $results);
        if ($section === 'speech') {
            // Only this fixed stage name and its file digest reach the hosted report.
            writeJson(ARTIFACTS . "/speech-$stage.json", ['status' => 'FAIL']);
        }
        capture("failed-$section");
    }
    $results[$section]['events'] = observations($section);
    if ($section === 'editors' || $section === 'plots') {
        $pages[$section] = array_intersect_key($results[$section], array_flip(['status', 'events']));
        writeJson(ARTIFACTS . '/component-events.json', $pages);
    }
    writeJson(ARTIFACTS . '/observations.json', $results);
    echo "$section: " . ($results[$section]['reason'] ?? 'PASS') . "\n";
}
ensure(array_all($results, static fn($case) => $case['status'] === 'PASS'), 'Feature probe failed');
