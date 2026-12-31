<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/verify-build.php';
require_once __DIR__ . '/android-native-suite.php';
require_once __DIR__ . '/android-apps.php';

function testIntentEvidence(object $pins): void
{
    $base = '/home/runner/work/surface/surface';
    $host = 'Linux example';
    $apps = '/tmp/surface-acceptance-' . str_repeat('b', 24) . '/android-plugins';
    $provider = "$apps-provider.apk";
    $cli = dirname($apps) . '/Установка SDK/surface';
    $php = '/usr/bin/php8.5';
    $wrapper = ['bash', "$base/tests/loopback-only.sh"];
    $digest = hash('sha256', 'local test fixture');
    $runtime = hash('sha256', 'runtime');
    $builds = [];
    $cases = [];
    $names = ['device', 'plugins', 'intents', 'providers', 'checks', 'extensions', 'storage', 'biometrics'];
    $ids = [
        'actions' => 'actions',
        'biometrics' => 'bioprobe',
        'checks' => 'checks',
        'device' => 'device',
        'extensions' => 'extensions',
        'features' => 'features',
        'intents' => 'intents',
        'plugins' => 'plugins',
        'radio' => 'pluginsprobe',
        'storage' => 'teststorage',
    ];
    foreach ($ids as $name => $id) {
        $builds[$name] = [
            'id' => "dev.surfacephp.$id",
            'status' => 'PASS',
            'apkSha256' => hash('sha256', "$name.apk"),
            'versionName' => $pins->sdk,
            'versionCode' => androidVersionCode($pins->sdk),
            'dexCount' => 2,
            'compressedRuntimeSha256' => $runtime,
        ];
    }
    $evidence = [];
    foreach ($names as $name) {
        [$project, $driver, $args] = NATIVE_CASES[$name];
        $row = $builds[$project];
        $args = str_replace(['{apk}', '{app}', '{provider}'], ["$apps/$project.apk", $row['id'], $provider], $args);
        $cases[$name] = $row
        + [
            'command' => [$php, "$base/tests/android-$driver.php", ...$args],
            'exit' => 0,
            'seconds' => 20,
            'versionPinned' => true,
            'testSha256' => hash_file('sha256', __DIR__ . "/android-$driver.php"),
            'logSha256' => hash('sha256', "$name.log"),
        ];
        $evidence["android-plugins-main/$name/test.log"] = $cases[$name]['logSha256'];
        $evidence["android-plugins-main/$name/crashes.txt"] = hash('sha256', '');
    }
    foreach (array_keys($ids) as $app) {
        [, $dir, $list] = APP_SOURCES[$app];
        $list ??= array_map('basename', preg_grep(
            '~^surfacephp/~',
            array_keys((array) readJson("$dir/composer.json")->require),
        ));
        $registry = $native = $packages = [];
        foreach ($list as $package) {
            $packages["surfacephp/$package"] = $pins->plugins->$package;
            $spec = readJson(ROOT . '/' . publicPluginPath($package) . '/composer.json')->extra->surfacephp ?? null;
            if (isset($spec->android)) {
                $registry[$spec->plugin] = $spec->android->class;
            } elseif (isset($spec->plugin)) {
                $native[] = $spec->plugin;
            }
        }
        if ($app === 'storage') {
            $helper = readJson(__DIR__ . '/runtime/keystore-fixture/composer.json');
            $packages[$helper->name] = '1.0.0';
            $registry[$helper->extra->surfacephp->plugin] = $helper->extra->surfacephp->android->class;
        }
        $builds[$app] += compact('native', 'packages')
        + [
            'entrySha256' => hash_file('sha256', "$dir/app.php"),
            'registry' => (object) $registry,
        ];
    }
    $session = [
        'host' => $host,
        'device' => 'google/sdk_gphone64_x86_64/emu64xa:15/example',
        'providerSha256' => $digest,
        'cases' => $cases,
    ];
    $main = 'profile/android-plugins-main';
    $profile = [
        'host' => $host,
        'version' => $pins->sdk,
        'tests' => [
            'install' => ['commands' => [null, ['argv' => [$cli, '--version']]]],
            'profile/android-plugins-build' => [
                'level' => 'build',
                'status' => 'PASS',
                'commands' => [
                    [
                        'argv' => [...$wrapper, 'bash', "$base/tests/android-provider/build.sh", $provider],
                        'cwd' => $base,
                        'exit' => 0,
                        'timeoutSeconds' => 360,
                        'log' => 'profiles/android-plugins-provider.log',
                    ],
                    [
                        'cwd' => $base,
                        'exit' => 0,
                        'timeoutSeconds' => 7200,
                        'log' => 'profiles/android-plugins-build.log',
                        'argv' => [
                            ...$wrapper,
                            $php,
                            "$base/tests/android-apps.php",
                            $cli,
                            $apps,
                            ...profileOptions('--app', array_keys($ids)),
                        ],
                    ],
                ],
            ],
            $main => [
                'level' => 'emulator',
                'status' => 'PASS',
                'packages' => explode(
                    ' ',
                    'background-tasks biometrics ble calendar camera contacts device files force-update haptics location '
                    . 'native-maps nfc permissions photos push qr-scanner screenshots secure-storage share shortcuts speech text-to-speech',
                ),
                'commands' => [[
                    'argv' => [
                        ...$wrapper,
                        'bash',
                        "$base/tests/run-android-emulator.sh",
                        'suite',
                        $php,
                        "$base/tests/android-native-suite.php",
                        $apps,
                        "$base/observations/profiles/profiles/android-plugins-main",
                        '--provider',
                        $provider,
                        ...profileOptions('--case', $names),
                    ],
                    'cwd' => $base,
                    'exit' => 0,
                    'timeoutSeconds' => 4320,
                    'log' => 'profiles/android-plugins-main.log',
                ]],
                'inputs' => [$provider => $digest],
                'evidence' => $evidence,
            ],
            'profile/android-plugins-features' => ['inputs' => [$provider => $digest]],
        ],
    ];
    $bytes = testReportJson(compact('profile', 'session', 'builds'));
    $verify = static fn($r) => verifyIntentSession($r->profile, $r->session, $r->builds, $runtime);
    $verify(json_decode($bytes, flags: JSON_THROW_ON_ERROR));
    $changes = [
        static fn($r) => $r->builds->intents->entrySha256 = $digest,
        static fn($r) => $r->builds->intents->native = ['device'],
        static fn($r) => $r->builds->intents->registry->calendar = 'other',
        static fn($r) => $r->builds->intents->packages->{'surfacephp/calendar'} = 'dev',
        static fn($r) => $r->builds->intents->dexCount = 0,
        static fn($r) => $r->builds->intents->compressedRuntimeSha256 = $digest,
        static fn($r) => $r->builds->plugins->id = 'dev.surfacephp.intents',
        static fn($r) => $r->builds->radio->apkSha256 = $r->builds->features->apkSha256,
        static fn($r) => $r->builds->device->native = [],
        static fn($r) => $r->builds->storage->registry->test_storage = 'changed',
        static fn($r) => $r->builds->checks->packages->{'surfacephp/qr-scanner'} = 'dev',
        static fn($r) => $r->builds->actions->entrySha256 = $r->builds->features->entrySha256,
        static fn($r) => $r->builds->features->registry->extra = 'other',
        static fn($r) => $r->profile->tests->$main->commands[0]->exit = 1,
        static fn($r) => $r->profile->tests->{'profile/android-plugins-build'}->commands[1]->timeoutSeconds = 1,
        static fn($r) => $r->session->extensionFilter = 'single',
        static fn($r) => $r->session->providerSha256 = $runtime,
        static fn($r) => $r->session->host = 'other',
        static fn($r) => $r->session->cases->intents->apkSha256 = $digest,
        static fn($r) => $r->session->cases->providers->command[3] = 'other.apk',
        static fn($r) => $r->session->cases->providers->status = 'FAIL',
        static fn($r) => $r->session->cases->intents->testSha256 = $digest,
        static fn($r) => $r->session->cases->intents->logSha256 = $digest,
        static fn($r) => $r->session->cases->providers->versionPinned = false,
        static fn($r) => $r->session->cases->intents->versionCode = 1,
        static fn($r) => $r->profile->tests->$main->commands[0]->argv[10] = 'other.apk',
        static fn($r) => $r->profile->tests->$main->evidence->{'android-plugins-main/intents/crashes.txt'} = $digest,
        static fn($r) => $r->profile->tests->$main->evidence->{'android-plugins-main/providers/failure.png'} = $digest,
    ];
    foreach ($changes as $change) {
        $bad = json_decode($bytes, flags: JSON_THROW_ON_ERROR);
        $change($bad);
        rcRefuse(fn() => $verify($bad));
    }
    $windows = testIntentWindows();
    $local = testLocalCalendar();
    echo
        'PASS: refused ', count($changes), " Android sessions, $windows window histories and $local calendar results\n";
}

function testIntentWindows(): int
{
    $calendar = 'com.google.android.calendar/com.google.android.calendar.AllInOneCalendarActivity';
    $contact = 'com.google.android.contacts/com.google.android.contacts.ContactsEditorliteActivity';
    $account = 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.ErrorActivity';
    $ready = hash('sha256', 'ready');
    $old = hash('sha256', 'old');
    $frame = static fn($before, $after, $digest) => (object) [
        'before' => $before,
        'after' => $after,
        'sha256' => $digest,
    ];
    $pending = $frame(null, $contact, $old);
    $pending->ready = false;
    $saved = $frame($contact, $contact, $ready);
    $saved->ready = true;
    $word = static fn(int $top, string $text) => "5\t1\t1\t1\t1\t1\t43\t$top\t72\t30\t99\t$text\n";
    $details = 'Add to contacts First name Surface Last name Probe Phone 555-0100';
    $sheet =
        $word(197, 'Pending')
        . $word(1100, 'Speech: available')
        . $word(1217, 'Add to contacts')
        . $word(1475, 'First name Surface')
        . $word(1666, 'Last name Probe')
        . $word(1878, 'Phone 555-0100');
    ensure(
        contactSheetText($sheet) === $details
        && contactSheetText($word(1136, 'Pending') . $word(1137, 'Editor')) === 'Editor',
        'Incorrect editor bounds',
    );
    rcRefuse(fn() => contactSheetText($word(2390, 'Surface')), 'Invalid Android text bounds');
    rcRefuse(fn() => contactSheetText($word(-1, 'Probe')), 'Invalid Android text bounds');
    $contactFrames = [[$old, 'Pending'], [$ready, $details]];
    $agenda = $frame($calendar, $calendar, $ready);
    $agenda->ready = true;
    $event = $frame($calendar, $calendar, $ready);
    $event->title = true;
    $event->empty = false;
    $event->result = 'editor';
    $transfer = rcChange($event, ['after' => $account, 'result' => null, 'title' => false, 'sha256' => $old]);
    $offline = rcChange($event, [
        'before' => $account,
        'after' => $account,
        'result' => 'account-required',
        'title' => false,
    ]);
    $empty = rcChange($event, ['result' => 'no-calendars', 'empty' => true, 'title' => false]);
    $eventFrames = [[$ready, 'Surface Meeting']];
    $offlineFrames = [
        [$old,   'Checking info...'],
        [$ready, 'You do not have a network connection.'],
    ];
    $unreachable = rcChange($offline, ['result' => 'account-unreachable']);
    $failure = 'Something went wrong There was a problem communicating with Google servers. Try again later.';
    $failedFrame = [[$ready, "5:44 $failure"]];
    $wifi =
        "Something went wrong You don't have a network connection. This could be a temporary problem. "
        . 'Try again or connect to another Wi-Fi network.';
    $networkFrame = [[$ready, "7:48 O $wifi"]];
    $other = str_replace('ErrorActivity', 'PreAddAccountActivity', $account);
    $wrongClass = rcChange($unreachable, ['before' => $other, 'after' => $other]);
    ensure(
        verifyIntentHistory('Contact', [$pending, $saved], $contactFrames, $ready) === 'contact'
        && verifyIntentHistory('Agenda', [$agenda], [[$ready, 'June 2030']], $ready) === 'agenda'
        && verifyIntentHistory('Event', [$event], $eventFrames, $ready) === 'editor'
        && verifyIntentHistory('Event', [$empty], [[$ready, 'No calendars']], $ready) === 'no-calendars'
        && verifyIntentHistory('Event', [$transfer, $offline], $offlineFrames, $ready) === 'account-required'
        && verifyIntentHistory('Event', [$unreachable], $failedFrame, $ready) === 'account-unreachable'
        && verifyIntentHistory('Event', [$unreachable], $networkFrame, $ready) === 'account-unreachable',
        'Wrong handler',
    );
    $bad = [
        ['Contact', [$saved], [[$ready, 'Pending ' . $details]], $ready],
        ['Contact', [$saved], [[$ready, str_replace('555-0100', '555-0101', $details)]], $ready],
        ['Contact', [$saved], [[$ready, str_replace('Probe', '', $details)]], $ready],
        ['Contact', [$saved], [[$ready, $details . '0']], $ready],
        ['Contact', [$saved], [[$ready, 'Surface Probe 555-0100']], $ready],
        ['Contact', [$saved], [[$ready, contactSheetText($word(1100, $details))]], $ready],
        ['Contact', [$saved], [[$ready, contactSheetText($sheet . $word(1152, 'Pending'))]], $ready],
        [
            'Contact',
            [rcChange($saved, ['before' => $contact . 'Other', 'after' => $contact . 'Other'])],
            [[$ready, $details]],
            $ready,
        ],
        ['Contact', [$pending, $saved], $contactFrames, $old],
        ['Contact', [$saved, $saved], [[$ready, $details], [$ready, $details]], $ready],
        ['Contact', [$agenda], [[$ready, $details]], $ready],
        ['Agenda', [$agenda], [[$ready, 'June 2026']], $ready],
        ['Agenda', [$saved], [[$ready, 'June 2030']], $ready],
        ['Event', [], [], $ready],
        ['Event', [$event], [], $ready],
        ['Event', [rcChange($event, ['after' => null])], $eventFrames, $ready],
        ['Event', [rcChange($event, ['title' => false])], $eventFrames, $ready],
        ['Event', [rcChange($event, ['result' => 'no-calendars'])], $eventFrames, $ready],
        ['Event', [$event], [[$old, 'Surface Meeting']], $ready],
        ['Event', [$event], [[$ready, 'Surface Meeting No calendars']], $ready],
        ['Event', [$offline], $eventFrames, $ready],
        ['Event', [$offline], [[$ready, '']], $ready],
        ['Event', [$offline], [[$ready, 'Checking info... Pending']], $ready],
        ['Event', [$empty], $eventFrames, $ready],
        ['Event', [$transfer], [$offlineFrames[0]], $old],
        ['Event', [$transfer, $offline], $offlineFrames, $old],
        ['Event', [rcChange($offline, ['before' => "other/$account"])], [$offlineFrames[1]], $ready],
        ['Event', [$offline], $failedFrame, $ready],
        ['Event', [$unreachable], [$offlineFrames[1]], $ready],
        ['Event', [$wrongClass], $failedFrame, $ready],
        ['Event', [rcChange($unreachable, ['after' => $other])], $failedFrame, $ready],
        ['Event', [$unreachable], [[$ready, 'Something went wrong']], $ready],
        ['Event', [$unreachable], [[$ready, str_replace('Google', 'a service', $failure)]], $ready],
        ['Event', [$unreachable], [[$ready, str_replace('Try again later.', '', $failure)]], $ready],
        ['Event', [$unreachable], [[$ready, "Pending $failure"]], $ready],
        ['Event', [$unreachable], [[$ready, "Checking info... $failure"]], $ready],
        ['Event', [$unreachable], [[$ready, "No calendars $failure"]], $ready],
        ['Event', [$unreachable], [[$ready, "Surface Meeting $failure"]], $ready],
        ['Event', [$unreachable, $unreachable], [...$failedFrame, ...$failedFrame], $ready],
        ['Event', [$offline], $networkFrame, $ready],
        ['Event', [$wrongClass], $networkFrame, $ready],
        ['Event', [rcChange($unreachable, ['before' => $other])], $networkFrame, $ready],
        ['Event', [$unreachable], [[$ready, "Checking info... $wifi"]], $ready],
        ['Event', [$unreachable], [[$ready, "Pending $wifi"]], $ready],
        ['Event', [$unreachable], [[$ready, "$failure $wifi"]], $ready],
        ['Event', [$unreachable], [[$ready, "$wifi No connection"]], $ready],
        ['Event', [$offline], [[$ready, str_replace('Something went wrong ', '', $wifi)]], $ready],
        ['Event', [$unreachable], [[$ready, str_replace('Wi-Fi', 'mobile', $wifi)]], $ready],
        ['Event', [$unreachable], [[$ready, "Something went wrong You don't have a network connection."]], $ready],
    ];
    foreach ($bad as $arguments) {
        rcRefuse(fn() => verifyIntentHistory(...$arguments));
    }
    return count($bad) + 2;
}

function testLocalCalendar(): int
{
    $start = 1_800_003_605_000;
    $end = $start + 1_800_000;
    $log = "Local calendar: cancelled rows 0\nLocal calendar: saved $start $end\nSpeech recognition and Calendar INSERT passed\n";
    $frames = [];
    $hashes = [];
    foreach ([
        'editor' => 'Save Surface Meeting',
        'closed' => 'Ready',
        'Save' => 'Save Surface Meeting',
        'confirmed' => 'Saved',
    ] as $key => $text) {
        $hashes[$key] = hash('sha256', $text);
        $frames[$key] = [$hashes[$key], $text];
    }
    $event = (object) [
        'before' => 1_800_000_000,
        'after' => 1_800_000_008,
        'start' => $start,
        'end' => $end,
        'frames' => (object) $hashes,
        'cancelledRows' => 0,
        'driverSha256' => hash_file('sha256', __DIR__ . '/android-providers.php'),
        'providerSha256' => hash_file('sha256', __DIR__ . '/android-provider/LocalCalendar.java'),
    ];
    verifyLocalCalendar($event, $frames, $log);
    $changes = [
        ['cancelledRows' => 1],
        ['cancelledRows' => '0'],
        ['providerSha256' => $hashes['Save']],
        ['driverSha256' => $hashes['closed']],
        ['before' => $event->before + 6],
        ['after' => $event->before + 4],
        ['after' => $event->before + 120],
        ['before' => 0],
        ['start' => $start + 1, 'end' => $end + 1],
        ['start' => (string) $start],
        ['end' => $end + 1],
        ['frames' => rcChange($event->frames, ['confirmed' => $hashes['closed']])],
    ];
    foreach ($changes as $change) {
        rcRefuse(fn() => verifyLocalCalendar(rcChange($event, $change), $frames, $log));
    }
    foreach ($frames as $key => [$hash]) {
        rcRefuse(fn() => verifyLocalCalendar(
            $event,
            array_replace($frames, [$key => [$hash, 'Pending']]),
            $log,
        ), "Missing local calendar state: $key");
    }
    $logs = [
        '',
        $log . $log,
        str_replace('rows 0', 'rows 1', $log),
        str_replace((string) $start, (string) $end, $log),
        "surface: error\n" . $log,
    ];
    foreach ($logs as $bad) {
        rcRefuse(fn() => verifyLocalCalendar($event, $frames, $bad));
    }
    return count($changes) + count($frames) + count($logs);
}

if (realpath($argv[0]) === __FILE__) {
    testIntentEvidence(readJson(ROOT . '/scripts/component-versions.json'));
}
