<?php

declare(strict_types=1);

require __DIR__ . '/android.php';

ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038'
    && getenv('SURFACE_ANDROID_TEST_WORK'),
    'Use suite mode with disposable storage',
);
android('dev.surfacephp.extensions', dirname($argv[1]) . '/extension-test');
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Expected a test emulator');
ensure(deviceShell('getprop', 'ro.build.version.sdk') === '35', 'Use the Android 15 image');
adb('install', '-r', $argv[1]);
adb('install', '-r', $argv[2]);

function control(string $label, string $package, float $timeout = 12): array
{
    return until(
        static function () use ($label, $package) {
            foreach (nodes() as $item) {
                if (
                    str_ends_with($item['package'], $package)
                    && $item['enabled'] === 'true'
                    && (
                        strcasecmp($item['text'], $label) === 0
                        || strcasecmp($item['content-desc'], $label) === 0
                        || basename($item['resource-id']) === $label
                    )
                ) {
                    return $item;
                }
            }
            return null;
        },
        "$package: $label",
        $timeout,
    );
}

function expectStatus(string $text, string $name): void
{
    control($text, PACKAGE);
    capture($name);
    echo "$name: $text\n";
}

function pressApp(string $label): void
{
    tapNode(appButton($label));
}

function fixtureLog(string $expected): void
{
    until(
        static function () use ($expected) {
            $log = deviceShell('logcat', '-d', '-s', 'SurfaceFixture:I', 'AndroidRuntime:E');
            file_put_contents(ARTIFACTS . '/fixture.log', $log);
            return str_contains($log, $expected);
        },
        $expected,
        8,
    );
}

function projection(bool $start): void
{
    if ($start) {
        deviceShell('am', 'start', '-W', '-n', 'dev.surfacephp.fixture/.TestProjection');
        $consent = control('button1', 'com.android.systemui');
        ensure(preg_match('/^Start/i', $consent['text']) === 1, 'Unexpected projection consent dialog');
        capture('projection-consent');
        tapNode($consent);
    } else {
        // The projection adds a second display with mCurrentFocus=null. Inspect
        // every display rather than taking the first window manager record.
        until(
            static function () {
                $displays = deviceShell('dumpsys', 'window', 'displays');
                preg_match_all('/^.*mCurrentFocus=.*$/m', $displays, $lines);
                file_put_contents(ARTIFACTS . '/recording-focus.txt', implode("\n", $lines[0]));
                return array_any($lines[0], static fn($line) => str_contains($line, PACKAGE));
            },
            'Observed window in front',
            6,
        );
        deviceShell('am', 'broadcast', '-n', 'dev.surfacephp.fixture/.TestProjection\$Stop');
    }
    fixtureLog($start ? 'Projection ready' : 'Projection stopped');
    if ($start) {
        deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    }
    $state = deviceShell('dumpsys', 'media_projection');
    file_put_contents(ARTIFACTS . '/projection-' . ($start ? 'active' : 'stopped') . '.txt', $state);
    ensure(str_contains($state, 'dev.surfacephp.fixture') === $start, 'Unexpected MediaProjection service state');
}

function recordingTransition(string $expected, string $name): void
{
    until(
        static function () use ($expected) {
            pressApp('Transition');
            $state = until(
                static function () {
                    foreach (nodes() as $item) {
                        if (
                            $item['package'] === PACKAGE
                            && ($item['text'] === 'Empty queue' || str_starts_with($item['text'], 'Recording '))
                        ) {
                            return $item['text'];
                        }
                    }
                    return null;
                },
                'Recording transition',
                5,
            );
            ensure($state === 'Empty queue' || $state === $expected, "Unexpected recording event: $state");
            return $state === $expected;
        },
        $expected,
        12,
    );
    capture($name);
    echo "$name: $expected\n";
}

function chooseDocuments(string $label, string ...$names): void
{
    pressApp($label);
    until(static fn() => str_contains(focus(), '.documentsui'), 'Document picker', 8);
    if (!$names) {
        capture('picker');
        pressKey('BACK');
        return;
    }
    if (!array_any(nodes(), static fn($item) => $item['text'] === $names[0])) {
        tapNode(control('Show roots', '.documentsui'));
        tapNode(control('Downloads', '.documentsui'));
    }
    $first = control($names[0], '.documentsui');
    if (count($names) === 1) {
        tapNode($first);
        return;
    }
    preg_match_all('/\d+/', $first['bounds'], $matches);
    [$x, $y, $right, $bottom] = $matches[0];
    $px = (string) intdiv($x + $right, 2);
    $py = (string) intdiv($y + $bottom, 2);
    deviceShell('input', 'swipe', $px, $py, $px, $py, '730');
    foreach (array_slice($names, 1) as $name) {
        tapNode(control($name, '.documentsui'));
    }
    $button = control('action_menu_select', '.documentsui');
    ensure(strcasecmp($button['text'], 'Select') === 0, 'Unexpected picker action');
    capture("selection-$label-" . end($names));
    tapNode($button);
}

function chooseTarget(string $label, string $kind): void
{
    pressApp($label);
    until(static fn() => str_contains(focus(), 'ChooserActivity'), 'System chooser', 8);
    control('chooser_header', 'intentresolver');
    [$w, $h] = getimagesize(capture("chooser-$label"));
    deviceShell(
        'input',
        'swipe',
        (string) intdiv($w, 2),
        (string) round($h * .7),
        (string) intdiv($w, 2),
        (string) round($h * .12),
        '450',
    );
    tapNode(control('TextProbe', ''));
    fixtureLog($kind . ' verified');
    $prefix = $label === 'Message' ? 'Text' : 'File';
    expectStatus("$prefix target dev.surfacephp.fixture", "$label-received");
}

$scenarios = [
    'shield' => static function (): void {
        pressApp('Shield');
        expectStatus('Shield and PNG verified', 'guard');
    },
    'pattern' => static function (): void {
        pressApp('Pattern');
        until(
            static fn() => array_any(nodes(), static fn($n) => str_starts_with($n['text'], 'Pattern requested')),
            'Waveform',
            8,
        );
        capture('haptics');
        $history = deviceShell('dumpsys', 'vibrator_manager');
        file_put_contents(ARTIFACTS . '/vibrations.txt', $history);
        ensure(
            str_contains($history, PACKAGE)
            && str_contains($history, '47')
            && str_contains($history, '123')
            && str_contains($history, '71'),
            'Missing waveform in the vibrator service history',
        );
    },
    'observer' => static function (): void {
        pressApp('Observe');
        expectStatus('Watching idle', 'watching');
        pressApp('Transition');
        expectStatus('Empty queue', 'empty');
        projection(true);
        recordingTransition('Recording started', 'start');
        projection(false);
        recordingTransition('Recording ended', 'end');
        pressApp('Release');
        expectStatus('Observer released', 'release');
        pressApp('Observe');
        expectStatus('Watching idle', 'restart');
        pressApp('Release');
        expectStatus('Observer released', 'release-again');
    },
    'chooser' => static function (): void {
        pressApp('Message');
        until(static fn() => str_contains(focus(), 'ChooserActivity'), 'Chooser', 10);
        control('chooser_header', 'intentresolver');
        pressKey('BACK');
        expectStatus('Chooser dismissed', 'chooser-cancel');
        chooseTarget('Message', 'Text');
        chooseTarget('Attachments', 'Files');
    },
    'documents' => static function (): void {
        $files = [
            'Alpha.txt' => "Surface Alpha\n",
            'Bravo.txt' => "Surface Bravo\n",
            'Large.txt' => str_repeat('b', 1048572),
            'Stream.txt' => str_repeat("Surface sample\n", 8000),
            'StreamLarge.txt' => str_repeat("Surface sample\n", 80000),
        ];
        foreach ($files as $file => $bytes) {
            $local = ARTIFACTS . "/$file";
            file_put_contents($local, $bytes);
            adb('push', $local, "/sdcard/Download/$file");
            deviceShell(
                'am',
                'broadcast',
                '-a',
                'android.intent.action.MEDIA_SCANNER_SCAN_FILE',
                '-d',
                "file:///sdcard/Download/$file",
            );
            unlink($local);
        }
        chooseDocuments('Multiple');
        expectStatus('Cancelled', 'cancel');
        chooseDocuments('Single', 'Alpha.txt');
        expectStatus('Alpha verified', 'single');
        chooseDocuments('Multiple', 'Alpha.txt', 'Bravo.txt');
        expectStatus('Both documents verified', 'multiple');
        chooseDocuments('Limit', 'Alpha.txt', 'Bravo.txt');
        expectStatus('Too many documents selected', 'limit');
        chooseDocuments('Multiple', 'Alpha.txt', 'Large.txt');
        expectStatus('Selected documents exceed the 1 MiB limit', 'size');
        chooseDocuments('Stream', 'Stream.txt');
        expectStatus('Stream and close verified', 'stream');
        chooseDocuments('Stream', 'StreamLarge.txt');
        expectStatus('Large stream verified', 'large-stream');
        chooseDocuments('Multiple', 'Alpha.txt', 'Bravo.txt');
        expectStatus('Both documents verified', 'again');
    },
];
$summary = [];
if ($only = getenv('SURFACE_ANDROID_EXTENSION_CASE')) {
    ensure(isset($scenarios[$only]), 'Unknown extension case');
    $scenarios = [$only => $scenarios[$only]];
}
foreach ($scenarios as $name => $scenario) {
    try {
        launch();
        control('Ready', PACKAGE);
        $scenario();
        $summary[$name] = ['status' => 'PASS'];
    } catch (Throwable $e) {
        $summary[$name] = ['status' => 'FAIL', 'reason' => $e->getMessage(), 'focus' => focus()];
        capture("failed-$name");
        file_put_contents(ARTIFACTS . "/nodes-$name.json", json_encode(nodes(), JSON_PRETTY_PRINT));
        deviceShell('am', 'force-stop', 'dev.surfacephp.fixture');
    }
    echo $name, ': ', json_encode($summary[$name]), "\n";
    file_put_contents(ARTIFACTS . '/scenarios.json', json_encode($summary, JSON_PRETTY_PRINT));
}
ensure(array_all($summary, static fn($item) => $item['status'] === 'PASS'), 'Plugin interaction failed');
