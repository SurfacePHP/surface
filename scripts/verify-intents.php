<?php

declare(strict_types=1);

// Recompute the package versions, Java registrations and native library
// names from the checked-out manifests, independently of the APK builder.
function verifyAndroidPluginProjects(object $builds): void
{
    $versions = (array) readJson(__DIR__ . '/component-versions.json')->plugins;
    $groups = [
        'actions' => 'background-tasks ble camera clipboard force-update location native-maps network nfc notifications permissions qr-scanner share shortcuts text-to-speech',
        'biometrics' => 'biometrics',
        'checks' => 'background-tasks biometrics ble camera force-update haptics location native-maps nfc permissions qr-scanner share shortcuts',
        'device' => 'device',
        'extensions' => 'files haptics screenshots share',
        'features' => 'charts editor emoji-picker math photos push rich-editor speech syntax-highlight terminal',
        'intents' => 'calendar contacts photos push speech',
        'plugins' => 'background-tasks ble device force-update nfc screenshots shortcuts text-to-speech',
        'radio' => 'ble nfc text-to-speech',
        'storage' => 'secure-storage',
    ];
    $covered = [];
    foreach ($groups as $key => $list) {
        $app = match ($key) {
            'device' => 'examples/device',
            'extensions' => 'tests/runtime/plugin-extensions',
            'storage' => 'tests/runtime/secure-storage',
            'biometrics' => 'tests/runtime/biometrics',
            default => "tests/runtime/android-$key",
        };
        $packages = $registry = $native = [];
        foreach (explode(' ', $list) as $slug) {
            $manifest = readJson(ROOT . '/' . publicPluginPath($slug) . '/composer.json');
            ensure($manifest->name === "surfacephp/$slug" && isset($versions[$slug]), "Unpinned package: $slug");
            $packages[$manifest->name] = $covered[$slug] = $versions[$slug];
            $spec = $manifest->extra->surfacephp ?? null;
            if (isset($spec->android)) {
                $registry[$spec->plugin] = $spec->android->class;
            } elseif (isset($spec->plugin)) {
                $native[] = $spec->plugin;
            }
        }
        if ($key === 'storage') {
            $packages['fixture/test-storage'] = '1.0.0';
            $registry['test_storage'] = 'dev.surfacephp.fixture.TestStorage';
        }
        sort($native, SORT_STRING);
        $apk = $builds->$key;
        ensure($apk->entrySha256 === hash_file('sha256', ROOT . "/$app/app.php")
            && rcExactMap($apk->packages, $packages) && rcExactMap($apk->registry, $registry)
            && $apk->native === $native, "Wrong application or plugin set: $key");
    }
    ensure(count($covered) === 33 && $covered == stockGoPackages($versions), 'Incomplete plugin build coverage');
}

// In the main plugin session the system picker and the synthetic calendar
// provider run in separate installations of the same intents.apk.
function verifyIntentSession(object $profile, object $session, object $builds, string $runtime): void
{
    $base = '/home/runner/work/surface/surface';
    $cli = $profile->tests->install->commands[1]->argv[0];
    $apps = dirname($cli, 2) . '/android-plugins';
    $provider = "$apps-provider.apk";
    $php = '/usr/bin/php8.5';
    $loop = ['bash', "$base/tests/loopback-only.sh"];
    $build = $profile->tests->{'profile/android-plugins-build'};
    $main = $profile->tests->{'profile/android-plugins-main'};
    $features = $profile->tests->{'profile/android-plugins-features'};
    $projects = ['actions' => 'actions', 'biometrics' => 'bioprobe', 'checks' => 'checks', 'device' => 'device',
        'extensions' => 'extensions', 'features' => 'features', 'intents' => 'intents', 'plugins' => 'plugins',
        'radio' => 'pluginsprobe', 'storage' => 'teststorage'];
    $cases = ['device', 'plugins', 'intents', 'providers', 'checks', 'extensions', 'storage', 'biometrics'];
    $names = explode(' ', 'background-tasks biometrics ble calendar camera contacts device files force-update haptics location '
        . 'native-maps nfc permissions photos push qr-scanner screenshots secure-storage share shortcuts speech text-to-speech');
    ensure($build->status === 'PASS' && $main->status === 'PASS' && $build->level === 'build' && $main->level === 'emulator'
        && $main->packages === $names && array_column($build->commands, 'exit') === [0, 0]
        && array_column($build->commands, 'timeoutSeconds') === [360, 7200]
        && array_column($build->commands, 'cwd') === [$base, $base] && $main->commands[0]->exit === 0
        && array_column($build->commands, 'log') === ['profiles/android-plugins-provider.log', 'profiles/android-plugins-build.log']
        && preg_match('~^/tmp/surface-acceptance-[a-f0-9]{24}/android-plugins$~D', $apps)
        && $cli === dirname($apps) . '/Установка SDK/surface'
        && array_column($build->commands, 'argv') === [
            [...$loop, 'bash', "$base/tests/android-provider/build.sh", $provider],
            [...$loop, $php, "$base/tests/android-apps.php", $cli, $apps, ...profileOptions('--app', array_keys($projects))]]
        && array_column($main->commands, 'argv') === [[...$loop, 'bash', "$base/tests/run-android-emulator.sh", 'suite',
            $php, "$base/tests/android-native-suite.php", $apps, "$base/observations/profiles/profiles/android-plugins-main",
            '--provider', $provider, ...profileOptions('--case', $cases)]]
        && $main->commands[0]->timeoutSeconds === 4320 && $main->commands[0]->cwd === $base
        && $main->commands[0]->log === 'profiles/android-plugins-main.log', 'Wrong Android plugin build or invocation');
    ensure($session->host === $profile->host && str_starts_with($session->device, 'google/sdk_gphone64_x86_64/emu64xa:15/')
        && rcHash($session->providerSha256) && $session->providerSha256 === $main->inputs->$provider
        && $session->providerSha256 === $features->inputs->$provider && !property_exists($session, 'extensionFilter')
        && array_keys((array) $builds) === array_keys($projects) && array_keys((array) $session->cases) === $cases,
        'Different emulator, provider or plugin test set');
    $hashes = [$session->providerSha256];
    foreach ($projects as $key => $id) {
        $apk = $builds->$key;
        ensure($apk->id === "dev.surfacephp.$id" && $apk->status === 'PASS' && $apk->versionName === $profile->version
            && $apk->versionCode === androidVersionCode($profile->version) && $apk->compressedRuntimeSha256 === $runtime
            && is_int($apk->dexCount) && $apk->dexCount > 0 && rcHash($apk->apkSha256)
            && !in_array($apk->apkSha256, $hashes, true), "Different plugin APK: $key");
        $hashes[] = $apk->apkSha256;
    }
    verifyAndroidPluginProjects($builds);
    foreach ($session->cases as $name => $row) {
        $key = $name === 'providers' ? 'intents' : $name;
        $file = "$apps/$key.apk";
        $args = match ($name) {
            'device', 'plugins' => ['--serial', 'emulator-5560', '--port', '5038', '--apk', $file,
                ...($name === 'plugins' ? ['--package', 'dev.surfacephp.plugins'] : [])],
            'intents' => ['emulator-5560', '5038', $file],
            'providers', 'checks', 'extensions' => [$file, $provider],
            'storage' => [$file],
            'biometrics' => [$file, 'biometrics'],
        };
        $script = ['plugins' => 'device', 'biometrics' => 'operations'][$name] ?? $name;
        rcInstalledCase($row, $builds->$key);
        $prefix = "android-plugins-main/$name";
        ensure($row->command === [$php, "$base/tests/android-$script.php", ...$args]
            && $row->testSha256 === hash_file('sha256', ROOT . "/tests/android-$script.php")
            && $row->logSha256 === $main->evidence->{"$prefix/test.log"}
            && $main->evidence->{"$prefix/crashes.txt"} === hash('sha256', '')
            && !property_exists($main->evidence, "$prefix/failure.png"), "Wrong plugin driver or crash: $name");
    }
}

// Reconstruct the words in the editor directly from the full screenshot.
// The caller is visible behind the Android 15 bottom sheet and may still
// say Pending. Its text cannot supply or invalidate any field in the sheet.
function contactSheetText(string $tsv): string
{
    $words = [];
    foreach (explode("\n", $tsv) as $row) {
        $values = explode("\t", $row, 12);
        if (count($values) !== 12 || $values[0] !== '5' || trim($values[11]) === '') continue;
        $top = (int) $values[7];
        $height = (int) $values[9];
        ensure($top >= 0 && $height > 0 && $top + $height <= 2400, 'Invalid Android text bounds');
        if ($top + intdiv($height, 2) >= 1152) $words[] = trim($values[11]);
    }
    return implode(' ', $words);
}

function intentFrame(string $path, bool $contact = false): array
{
    [$w, $h, $type] = getimagesize($path);
    ensure([$w, $h, $type] === [1080, 2400, IMAGETYPE_PNG], 'Different Android intent frame');
    $ocr = output(['/usr/bin/tesseract', $path, 'stdout', '-l', 'eng', '--psm', '11', ...($contact ? ['tsv'] : [])],
        env: ['PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8', 'OMP_THREAD_LIMIT' => '1']);
    return [hash_file('sha256', $path), $contact ? contactSheetText($ocr) : trim(preg_replace('/\s+/', ' ', $ocr))];
}

function intentActivity(?string $window, string $label): bool
{
    if ($window === null) return false;
    $package = $label === 'Contact' ? 'com\.(?:google\.)?android\.(?:apps\.)?contacts'
        : 'com\.(?:google\.)?android\.calendar';
    return preg_match('~^' . $package . '/[A-Za-z][A-Za-z0-9_.$]+$~D', $window) === 1
        || ($label === 'Event' && preg_match('~^com\.google\.android\.gms/com\.google\.android\.gms\.auth\.uiflows\.addaccount\.[A-Za-z0-9_$]+$~D', $window) === 1);
}

function verifyAccountFrame(string $activity, string $text): ?string
{
    if (preg_match('/temporary problem|another Wi-Fi network/', $text)) {
        $message = "Something went wrong You don't have a network connection. This could be a temporary problem. "
            . 'Try again or connect to another Wi-Fi network.';
        return $activity === 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.ErrorActivity'
            && !preg_match('/Checking info|communicating with Google/', $text)
            && preg_match('/(?:^| )' . preg_quote($message, '/') . '$/D', $text) ? 'account-unreachable' : null;
    }
    $prompt = preg_match('/Checking info|network connection/', $text);
    if (!preg_match('/Something went wrong|communicating with Google/', $text)) {
        return $prompt ? 'account-required' : null;
    }
    if ($prompt || $activity !== 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.ErrorActivity') {
        return null;
    }
    $message = 'Something went wrong There was a problem communicating with Google servers';
    return preg_match('/\b' . preg_quote($message, '/') . '\.? Try again later\b/', $text) ? 'account-unreachable' : null;
}

function verifyIntentHistory(string $label, array $samples, array $frames, string $final): string
{
    ensure(array_is_list($samples) && $samples && count($samples) <= 64 && array_keys($samples) === array_keys($frames),
        'Missing Android window history');
    foreach ($samples as $i => $sample) {
        [$digest, $text] = $frames[$i];
        ensure(is_object($sample) && property_exists($sample, 'before') && property_exists($sample, 'after')
            && ($sample->before === null || intentActivity($sample->before, $label))
            && ($sample->after === null || intentActivity($sample->after, $label))
            && rcHash($digest) && $sample->sha256 === $digest, "Changed $label frame or focus");
        $outcome = null;
        $title = str_contains($text, 'Surface Meeting');
        $empty = str_contains($text, 'No calendars');
        if ($sample->before !== null && $sample->before === $sample->after && !str_contains($text, 'Pending')) {
            $outcome = match ($label) {
                'Contact' => preg_match('/\.ContactsEditorlite(?:Activity)?$/D', $sample->before)
                    && preg_match('/\bAdd to contacts\b.*\bSurface\b.*\bProbe\b.*\b555-?0100\b/', $text) ? 'contact' : null,
                'Agenda' => str_contains($text, 'Jun') && str_contains($text, '2030') ? 'agenda' : null,
                'Event' => str_starts_with($sample->before, 'com.google.android.gms/')
                    ? (!$title && !$empty ? verifyAccountFrame($sample->before, $text) : null)
                    : ($empty && !$title ? 'no-calendars' : ($title && !$empty ? 'editor' : null)),
            };
        }
        $ready = $outcome !== null;
        ensure($ready === ($i === array_key_last($samples)) && ($label === 'Event'
            ? property_exists($sample, 'result') && $sample->result === $outcome && $sample->title === $title && $sample->empty === $empty
            : $sample->ready === $ready), "Premature or late $label result");
    }
    ensure($final === $digest && ($label !== 'Contact' || str_contains($sample->after, 'ContactsEditorlite')),
        "Wrong final $label frame or editor");
    return $outcome;
}

function verifyLocalCalendar(object $event, array $frames, string $log): void
{
    ensure($event->driverSha256 === hash_file('sha256', ROOT . '/tests/android-providers.php')
        && $event->providerSha256 === hash_file('sha256', ROOT . '/tests/android-provider/LocalCalendar.java')
        && $event->cancelledRows === 0 && array_keys($frames) === ['editor', 'closed', 'Save', 'confirmed']
        && rcExactMap($event->frames, array_map(static fn($frame) => $frame[0], $frames)), 'Wrong calendar provider or cancellation');
    foreach (['editor' => 'Meeting', 'closed' => 'Ready', 'Save' => 'Save', 'confirmed' => 'Saved'] as $key => $word) {
        [$hash, $text] = $frames[$key];
        ensure(rcHash($hash) && preg_match("/\\b$word\\b/", $text) && !str_contains($text, 'Pending'),
            "Missing local calendar state: $key");
    }
    ensure(array_all(['before','after','start','end'], static fn($key) => is_int($event->$key))
        && $event->before > 0 && $event->after >= $event->before && $event->after - $event->before < 120
        && $event->start >= ($event->before + 3600) * 1000 && $event->start <= ($event->after + 3600) * 1000
        && $event->start % 1000 === 0 && $event->end - $event->start === 1800000, 'Wrong saved calendar time');
    preg_match_all('/^Local calendar: (.+)$/m', $log, $matches);
    ensure($matches[1] === ['cancelled rows 0', "saved $event->start $event->end"]
        && substr_count($log, "Speech recognition and Calendar INSERT passed\n") === 1 && !str_contains($log, 'surface: '),
        'Different event count, order or time in the provider log');
}

function verifyIntentScreens(string $dir): array
{
    $report = readJson("$dir/intents/calendar.json");
    ensure($report->driverSha256 === hash_file('sha256', ROOT . '/tests/android-intents.php')
        && $report->parserSha256 === hash_file('sha256', ROOT . '/tests/calendar-window.php')
        && intentActivity($report->first, 'Event'), 'Wrong calendar driver or first window');
    $history = [];
    foreach (['Contact','Agenda','Event'] as $label) {
        $samples = $label === 'Event' ? $report->samples : readJson("$dir/intents/$label.json");
        ensure(is_array($samples) && array_is_list($samples) && count($samples) <= 64
            && count(glob("$dir/intents/$label-*.png")) === count($samples) + 1, 'Missing or extra transition frames');
        $frames = array_map(static fn($i) => intentFrame("$dir/intents/$label-$i.png", $label === 'Contact'), array_keys($samples));
        $final = hash_file('sha256', "$dir/intents/$label-result.png");
        $outcome = verifyIntentHistory($label, $samples, $frames, $final);
        $history[$label] = compact('outcome', 'samples');
    }
    $log = file_get_contents("$dir/intents/test.log");
    preg_match_all('/^Calendar hand-off: (.+)$/m', $log, $matches);
    ensure($matches[1] === [$history['Event']['outcome']] && !str_contains($log, 'surface: '), 'Wrong calendar hand-off');
    foreach (['intents/Cancelled' => '/\bCancelled\b/', 'intents/Saved' => '/\bSaved\b/',
        'intents/selected' => '/\bSurface Probe 555-?0100\b/', 'intents/dimensions' => '/64x32/',
        'intents/Verified' => '/\bVerified\b/', 'intents/not-allowed' => '/\bnot-allowed\b/i',
        'providers/speech' => '/\bTranscribed\b/'] as $path => $pattern) {
        [, $text] = intentFrame("$dir/$path.png");
        ensure(preg_match($pattern, $text) === 1 && !str_contains($text, 'Pending'), "Missing Android observation: $path");
    }
    $event = readJson("$dir/providers/calendar.json");
    foreach (['editor','closed','Save','confirmed'] as $key) $provider[$key] = intentFrame("$dir/providers/$key.png");
    verifyLocalCalendar($event, $provider, file_get_contents("$dir/providers/test.log"));
    return ['first' => $report->first, 'history' => $history, 'local' => $event];
}

function androidIntentProof(HostedBuild $build, string $root, object $producer, object $profile, string $runtime): array
{
    $name = "android-intents-{$producer->job->run_attempt}";
    [$proof, $folder] = secondaryInput($build, 'profiles', 'public-kit (android-plugins)', $name, $root);
    ensure($proof->job == $producer->job, 'Different intent job');
    $main = $profile->tests->{'profile/android-plugins-main'};
    $files = ['android-plugins-build.json' => $profile->tests->{'profile/android-plugins-build'}->manifestSha256];
    foreach ($main->evidence as $path => $hash) {
        if (preg_match('~^android-plugins-main/(?:results\.json|[a-z]+/crashes\.txt|intents/(?:(?:Contact|Agenda|Event)-(?:result|[0-9]+)\.png|'
            . '(?:Saved|selected|Cancelled|dimensions|Verified|not-allowed)\.png|(?:Contact|Agenda|calendar)\.json|test\.log)|'
            . 'providers/(?:calendar\.json|test\.log|(?:editor|closed|Save|confirmed|speech)\.png))$~D', $path)) {
            $files[$path] = $hash;
        }
    }
    ensure(rcExactMap($proof->files, $files), 'Different Android intent observations');
    return compact('proof') + verifyAndroidIntents($folder, $profile, $runtime);
}

function verifyAndroidIntents(string $folder, object $profile, string $runtime): array
{
    $dir = "$folder/android-plugins-main";
    $session = readJson("$dir/results.json");
    $manifest = readJson("$folder/android-plugins-build.json");
    verifyIntentSession($profile, $session, $manifest, $runtime);
    $result = verifyIntentScreens($dir);
    $system = $result['history']['Event']['outcome'];
    echo "Android contacts: saved and selected; agenda: June 2030; system calendar: $system; local calendar: 0 then 1 row\n";
    return compact('result') + ['apk' => $manifest->intents->apkSha256, 'provider' => $session->providerSha256];
}
