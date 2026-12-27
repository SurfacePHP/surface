<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
ensure(
    getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038'
    && getenv('SURFACE_ANDROID_TEST_WORK'),
    'Requires the disposable AVD',
);
android('dev.surfacephp.actions', dirname($argv[1]) . '/actions-test');
ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Expected an emulator');
$scan = ($argv[3] ?? '') === 'scan';

function wifiDisabled(): bool
{
    return preg_match('/^Wifi is disabled\r?$/m', deviceShell('cmd', 'wifi', 'status')) === 1;
}

function offline(): bool
{
    $wifi = deviceShell('settings', 'get', 'global', 'wifi_on');
    $disabled = wifiDisabled();
    $airplane = deviceShell('settings', 'get', 'global', 'airplane_mode_on');
    $active = (bool) preg_match('/Active default network:\s*[0-9]+/', deviceShell('dumpsys', 'connectivity'));
    $routes = [];
    foreach (['-4', '-6'] as $family) {
        preg_match_all('/^default\s.*$/m', deviceShell('ip', $family, 'route', 'show', 'table', 'all'), $matches);
        array_push($routes, ...$matches[0]);
    }
    file_put_contents(
        ARTIFACTS . '/network.jsonl',
        json_encode(compact('wifi', 'disabled', 'airplane', 'active', 'routes')) . "\n",
        FILE_APPEND,
    );
    $isolated =
        $airplane === '1'
        && $wifi === '0'
        && $disabled
        && !$active
        && array_all($routes, static fn($line) => str_starts_with($line, 'default dev dummy0 '));
    if (!$isolated && isset(ActionReport::$section)) {
        $reason = match (true) {
            $airplane !== '1' => 'airplane',
            !$disabled => 'radio',
            $active => 'active',
            $wifi === '3' => 'wifi-airplane',
            $wifi !== '0' => 'wifi',
            default => 'route',
        };
        writeJson(ARTIFACTS . "/network-$reason.json", ['status' => 'FAIL']);
    }
    return $isolated;
}

function isolateRadios(): void
{
    // svc is asynchronous. If airplane mode wins the race with Wi-Fi at
    // boot, Android may restore the emulator network or persist wifi_on=3.
    deviceShell('svc', 'data', 'disable');
    until(
        static function () {
            static $stable = 0;
            deviceShell('svc', 'wifi', 'disable');
            if (!wifiDisabled() || deviceShell('settings', 'get', 'global', 'wifi_on') !== '0') {
                $stable = 0;
                return false;
            }
            return ++$stable >= 3;
        },
        'Disable Wi-Fi before airplane mode',
        35,
        500000,
    );
    deviceShell('cmd', 'connectivity', 'airplane-mode', 'enable');
    until(
        static function () {
            deviceShell('svc', 'wifi', 'disable');
            deviceShell('svc', 'data', 'disable');
            return offline();
        },
        'Offline AVD',
        35,
    );
}

final class ActionReport
{
    public static array $results = [];
    public static string $section;
    public static string $stage = 'launch';
}

function action(string $label, bool $tap = true): void
{
    $section = ActionReport::$section;
    if ($tap)
        tapNode(appButton($label));
    until(
        static function () use ($label) {
            foreach (nodes() as $node) {
                if ($node['package'] !== PACKAGE)
                    continue;
                ensure(!str_starts_with($node['text'], 'Failed:'), $node['text']);
                if ($node['text'] === "$label verified")
                    return true;
            }
            return false;
        },
        "Visible $label result",
        $label === 'Position' ? 36 : 22,
    );
    $file = capture("$section-" . count(ActionReport::$results[$section]['steps']) . "-$label");
    ActionReport::$results[$section]['steps'][] = [
        'action' => $label,
        'result' => "$label verified",
        'image' => basename($file),
        'sha256' => hash_file('sha256', $file),
    ];
    echo "$section: $label verified\n";
    writeJson(ARTIFACTS . '/observations.json', ActionReport::$results);
}

function systemControl(string $name, string $package = '', float $timeout = 10): array
{
    return until(
        static function () use ($name, $package) {
            $ui = nodes();
            writeJson(ARTIFACTS . "/ui-$name.json", $ui);
            return array_find(
                $ui,
                static fn($node) => (
                    str_contains($node['package'], $package)
                    && $node['enabled'] === 'true'
                    && in_array($name, [basename($node['resource-id']), $node['text'], $node['content-desc']], true)
                ),
            );
        },
        "System UI: $name",
        $timeout,
    );
}

function fixture(string $message, int $count = 1): void
{
    until(
        static function () use ($message, $count) {
            $log = adb('logcat', '-d', '-v', 'raw', '-s', 'SurfaceFixture:I');
            file_put_contents(ARTIFACTS . '/provider.log', $log);
            return substr_count($log, $message) === $count;
        },
        "Fixture: $message ($count)",
        8,
    );
}

function permission(string $label, string $id): void
{
    tapNode(appButton($label));
    $control = systemControl($id, 'permissioncontroller');
    capture("permission-$label");
    tapNode($control);
    action($label, false);
}

function returnToApp(): void
{
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    until(static fn() => str_contains(focus(), PACKAGE), 'Surface is foreground', 12);
}

function background(): void
{
    pressKey('HOME');
    until(
        static function () {
            $state = deviceShell('dumpsys', 'activity', 'activities', PACKAGE);
            if (!str_contains(focus(), 'launcher') || !preg_match('/\b(?:mState|state)=STOPPED\b/', $state)) {
                return false;
            }
            file_put_contents(ARTIFACTS . '/' . ActionReport::$section . '-background.txt', $state);
            return true;
        },
        'Activity stopped in background',
        14,
    );
}

function testBasics(): void
{
    action('Invalid');
    action('Hardware');
    action('Offline');
    action('Clipboard');
    deviceShell('am', 'start', '-W', '-n', 'dev.surfacephp.fixture/.TestClipboard');
    fixture('Clipboard verified');
    action('Pasted');
    background();
    returnToApp();
    action('Offline');
    action('Hardware');
}

function testNfc(): void
{
    action('Nfc');
    deviceShell('am', 'start', '-W', '-n', 'dev.surfacephp.fixture/dev.surfacephp.plugins.nfc.Contracts');
    fixture('NDEF codec passed');
    fixture('Map intents passed');
    launch();
    action('Nfc');
}

function testQr(): void
{
    action('Camera');
    permission('DeniedQR', 'permission_deny_button');
    action('Camera');
    tapNode(appButton('CancelQR'));
    tapNode(systemControl('permission_allow_foreground_only_button', 'permissioncontroller'));
    $cancel = systemControl('Cancel', PACKAGE, 14);
    capture('scanner');
    tapNode($cancel);
    action('CancelQR', false);
    action('Allowed');
    tapNode(appButton('PauseQR'));
    systemControl('Scan a QR code or barcode', PACKAGE, 14);
    capture('scanner-formats');
    background();
    returnToApp();
    action('PauseQR', false);
    tapNode(appButton('CancelQR'));
    systemControl('Cancel', PACKAGE);
    pressKey('BACK');
    action('CancelQR', false);
}

function testScan(): void
{
    $image = getenv('SURFACE_ANDROID_CAMERA_IMAGE');
    ensure($image && is_file($image), 'Run tests/android-qr.php first');
    ActionReport::$results['scan']['camera'] = hash_file('sha256', $image);
    deviceShell('pm', 'grant', PACKAGE, 'android.permission.CAMERA');
    action('Allowed');
    action('Decode');
    action('Formats');
    launch();
    action('Decode');
}

function testLocation(): void
{
    tapNode(appButton('System'));
    deviceShell('cmd', 'location', 'set-location-enabled', 'true');
    permission('NoGPS', 'permission_deny_button');
    foreach (['COARSE', 'FINE'] as $type) {
        deviceShell('pm', 'grant', PACKAGE, "android.permission.ACCESS_{$type}_LOCATION");
    }
    deviceShell('cmd', 'location', 'set-location-enabled', 'false');
    until(
        static function () {
            $ui = nodes();
            $popup = array_find(
                $ui,
                static fn($node) => (
                    $node['package'] === 'com.google.android.gms'
                    && $node['text'] === 'No location access'
                ),
            );
            if ($popup !== null) {
                capture('location-disabled');
                tapNode(systemControl('Close', 'com.google.android.gms'));
                return false;
            }
            return array_any(
                $ui,
                static fn($node) => $node['package'] === PACKAGE && $node['content-desc'] === 'NoService',
            );
        },
        'Location disabled, return to test',
        18,
    );
    action('NoService');
    tapNode(appButton('Settings'));
    until(static fn() => str_contains(focus(), 'com.android.settings'), 'Location settings', 10);
    capture('location-settings');
    pressKey('BACK');
    action('Settings', false);
    deviceShell('cmd', 'location', 'set-location-enabled', 'true');
    action('Enabled');
    deviceShell('appops', 'set', 'com.android.shell', 'android:mock_location', 'allow');
    $added = false;
    try {
        deviceShell('cmd', 'location', 'providers', 'add-test-provider', 'fused', '--accuracy', '1');
        $added = true;
        deviceShell('cmd', 'location', 'providers', 'set-test-provider-enabled', 'fused', 'true');
        foreach (['first', 'retry'] as $name) {
            tapNode(appButton('Position'));
            deviceShell(
                'cmd',
                'location',
                'providers',
                'set-test-provider-location',
                'fused',
                '--location',
                '52.52,13.405',
                '--accuracy',
                '3',
            );
            action('Position', false);
            $location = deviceShell('dumpsys', 'location');
            preg_match_all('/^.*fused.*mock.*$/im', $location, $matches);
            writeJson(ARTIFACTS . "/position-$name.json", $matches[0]);
            ensure(count($matches[0]) > 0, 'Mock provider not observed');
            action('Enabled');
        }
    } finally {
        if ($added)
            deviceShell('cmd', 'location', 'providers', 'remove-test-provider', 'fused');
        deviceShell('appops', 'set', 'com.android.shell', 'android:mock_location', 'default');
    }
}

function testNotifications(): void
{
    tapNode(appButton('System'));
    permission('Deny', 'permission_deny_button');
    ensure(
        !str_contains(deviceShell('dumpsys', 'notification', '--noredact'), 'Surface delivery'),
        'Notification after refusal',
    );
    permission('Notify', 'permission_allow_button');
    deviceShell('cmd', 'statusbar', 'expand-notifications');
    try {
        systemControl('Surface delivery', 'com.android.systemui');
        systemControl('Parcel 7 ready', 'com.android.systemui');
        capture('notification');
    } finally {
        deviceShell('cmd', 'statusbar', 'collapse');
    }
}

function testJobs(): void
{
    tapNode(appButton('System'));
    foreach (['Plan', 'Cancel'] as $action) {
        action($action);
        $jobs = deviceShell('dumpsys', 'jobscheduler', PACKAGE);
        file_put_contents(ARTIFACTS . "/jobs-$action.txt", $jobs);
        $registered = preg_match('~JOB #[^\n]+/318:.*dev\.surfacephp\.actions~', $jobs);
        ensure((bool) $registered === ($action === 'Plan'), 'Unexpected scheduled job state');
    }
    pressKey('HOME');
    returnToApp();
    action('Plan');
    action('Cancel');
}

function testShare(): void
{
    tapNode(appButton('System'));
    tapNode(appButton('Share'));
    until(static fn() => str_contains(focus(), 'ChooserActivity'), 'Chooser', 10);
    // Window focus can change while the app is still drawing underneath.
    systemControl('Surface chooser test');
    [$w, $h] = getimagesize(capture('share-chooser'));
    deviceShell(
        'input',
        'swipe',
        (string) intdiv($w, 2),
        (string) round($h * .7),
        (string) intdiv($w, 2),
        (string) round($h * .12),
        '450',
    );
    tapNode(systemControl('TextProbe'));
    fixture('Text verified');
    action('Share', false);
}

function testLinks(): void
{
    ActionReport::$stage = 'offline';
    ensure(offline(), 'External service checks are offline only');
    // The first-run welcome page in a browser can discard the second URL.
    // Accept only exact URI matches in the disposable receiver.
    ActionReport::$stage = 'receiver';
    deviceShell(
        'am',
        'broadcast',
        '--user',
        '0',
        '-n',
        'dev.surfacephp.fixture/.MapSetup',
        '--include-stopped-packages',
    );
    fixture('Test links enabled');
    foreach (['com.google.android.apps.maps', 'com.android.chrome', 'com.android.vending'] as $app) {
        if (str_contains(deviceShell('pm', 'list', 'packages'), 'package:' . $app)) {
            deviceShell('pm', 'disable-user', '--user', '0', $app);
        }
    }
    // Package changes can invalidate the foreground hierarchy. Wait for
    // Android to resolve both schemes before opening the controls.
    foreach ([
        'geo' => 'geo:0,0',
        'maps' => 'https://www.google.com/maps/',
        'store' => 'https://play.google.com/store/',
    ] as $scheme => $uri) {
        ActionReport::$stage = "resolve-$scheme";
        until(
            static fn() => (
                deviceShell(
                    'cmd',
                    'package',
                    'resolve-activity',
                    '--brief',
                    '--components',
                    '--user',
                    '0',
                    '-a',
                    'android.intent.action.VIEW',
                    '-d',
                    $uri,
                ) === 'dev.surfacephp.fixture/.TestMap'
            ),
            "Fixture handler for $uri",
            10,
        );
    }
    ActionReport::$stage = 'controls';
    launch();
    tapNode(appButton('System'));
    foreach ([
        'Show' => 'Pin verified',
        'Search' => 'Query verified',
        'Directions' => 'Route verified',
        'Store' => 'Store link verified',
    ] as $action => $expected) {
        ActionReport::$stage = "tap-$action";
        tapNode(appButton($action));
        ActionReport::$stage = "intent-$action";
        fixture($expected);
        ActionReport::$stage = "result-$action";
        action($action, false);
    }
    ActionReport::$stage = 'network';
    ensure(offline(), 'Network state changed during intent tests');
}

function testShortcut(): void
{
    tapNode(appButton('Home'));
    action('Set');
    launch();
    tapNode(appButton('Home'));
    action('Empty');
    foreach (['cancel', 'add'] as $step) {
        tapNode(appButton('Pin'));
        $confirm = until(
            static function () use ($step) {
                $ui = nodes();
                writeJson(ARTIFACTS . "/pin-$step.json", $ui);
                return array_find(
                    $ui,
                    static fn($node) => (
                        str_contains($node['package'], 'launcher')
                        && $node['enabled'] === 'true'
                        && (
                            in_array(basename($node['resource-id']), ['add_button', 'accept', 'button1'], true)
                            || in_array(
                                strtolower($node['text']),
                                ['add', 'add automatically', 'add to home screen'],
                                true,
                            )
                        )
                    ),
                );
            },
            'Launcher pin request',
            10,
        );
        capture("pin-$step");
        if ($step === 'cancel') {
            pressKey('BACK');
            returnToApp();
            action('Pin', false);
            action('Empty');
        } else {
            tapNode($confirm);
        }
    }
    pressKey('HOME');
    $tile = systemControl('Inbox', 'launcher');
    capture('pinned');
    tapNode($tile);
    until(static fn() => str_contains(focus(), PACKAGE), 'Shortcut launch', 10);
    tapNode(appButton('Home'));
    action('Take');
    action('Remove');
}

function testVoice(): void
{
    // A test service holds the request and reports cancellation. Do not use a real voice.
    $engines = deviceShell(
        'cmd',
        'package',
        'query-services',
        '--brief',
        '--components',
        '-a',
        'android.intent.action.TTS_SERVICE',
    );
    file_put_contents(ARTIFACTS . '/engines.txt', $engines);
    foreach (explode("\n", $engines) as $engine) {
        if (preg_match('/^([\w.]+)\//', trim($engine), $match) && $match[1] !== 'dev.surfacephp.fixture') {
            deviceShell('pm', 'disable-user', '--user', '0', $match[1]);
        }
    }
    deviceShell('settings', 'put', 'secure', 'tts_default_synth', 'dev.surfacephp.fixture');
    // The platform's TtsEngines uses PackageManager.MATCH_DEFAULT_ONLY.
    $active = deviceShell(
        'cmd',
        'package',
        'query-services',
        '--brief',
        '--components',
        '--query-flags',
        '65536',
        '-a',
        'android.intent.action.TTS_SERVICE',
    );
    ensure(
        trim($active) === 'dev.surfacephp.fixture/.SilentEngine',
        'Expected only the non-recording, silent TTS fixture',
    );
    tapNode(appButton('Home'));
    action('Silent');
    action('Reject');
    fixture('Unsupported language requested');
    action('Speak');
    fixture('Speech held');
    action('Speaking');
    action('Stop');
    fixture('Speech stopped');
    action('Speak');
    fixture('Speech held', 2);
    background();
    fixture('Speech stopped', 2);
    returnToApp();
    action('Silent');
}

isolateRadios();
ensure(str_contains(adb('install', '-g', $argv[2]), 'Success'), 'Provider install');
ensure(str_contains(adb('install', $argv[1]), 'Success'), 'Application install');
ActionReport::$section = 'installed';
ensure(offline(), 'Expected offline AVD after installation');
$sections = $scan
    ? ['scan']
    : ['basics', 'nfc', 'qr', 'location', 'notifications', 'jobs', 'share', 'links', 'shortcut', 'voice'];
$only = getenv('SURFACE_ANDROID_ACTIONS');
if ($only && !$scan) {
    $sections = array_intersect($sections, explode(',', $only));
    ensure(count($sections) === count(explode(',', $only)), 'Invalid section');
}
foreach ($sections as $section) {
    ActionReport::$section = $section;
    ActionReport::$stage = 'launch';
    ActionReport::$results[$section] = ['steps' => []];
    try {
        launch();
        ('test' . ucfirst($section))();
        ActionReport::$results[$section]['status'] = 'PASS';
    } catch (Throwable $error) {
        ActionReport::$results[$section]['status'] = 'FAIL';
        ActionReport::$results[$section]['reason'] = $error->getMessage();
        writeJson(ARTIFACTS . '/observations.json', ActionReport::$results);
        if ($section === 'links') {
            // The hosted report retains file names and hashes, never the device log.
            writeJson(ARTIFACTS . '/links-' . ActionReport::$stage . '.json', ['status' => 'FAIL']);
        }
        echo "$section: {$error->getMessage()}\n";
        capture("failed-$section");
        writeJson(ARTIFACTS . "/failed-$section.json", nodes());
        file_put_contents(
            ARTIFACTS . "/failed-$section.log",
            adb(
                'logcat',
                '-d',
                '-v',
                'brief',
                '-s',
                'SurfaceFixture:I',
                'AndroidRuntime:E',
                'TextToSpeech:V',
                'TextToSpeechService:V',
                'SurfacePHP:D',
            ),
        );
        deviceShell('cmd', 'statusbar', 'collapse');
        pressKey('HOME');
    }
    writeJson(ARTIFACTS . '/observations.json', ActionReport::$results);
}
ensure(offline(), 'Expected offline AVD after test');
ensure(array_all(ActionReport::$results, static fn($item) => $item['status'] === 'PASS'), 'Android actions failed');
