<?php

declare(strict_types=1);

// Diagnostic only: use the proposed parsers, never a program or a command
// from an upload. These older runs cannot certify the new integration build.
require_once getcwd() . '/scripts/verify-build.php';

const SNAPSHOTS = [
    18245163637 => ['documents', '2fecb2a9b9dfadcf7c5c66585973c6c1fd1cbc1fb0fb01bf4cf408861f2af27f'],
    18241320068 => ['android-plugins-features', '17677acdd62b205fddfee39b9c6041739d04259550dea9f269be1ab57f422618'],
    18250126250 => ['android-plugins-main', '06a25f5247ae2d2e380a06ab28f3cbebef557236817dfba9fba3aed97aa9ba68'],
    18250431435 => ['android-plugins-main', 'b859b95312dc7a1bf8ba817f30523056d388ddb36272fead4d7bd0d487595057'],
    18252477272 => ['android-plugins-main', '735d270032ae35ba6b3a6b18b9e66f64f9c8a083c6e9337f348769d314e061e9'],
    18253021902 => ['android-plugins-main', '10b170cb4f6715d74a805b08f314a7c588e58308b58d68131bafb73da8390f31'],
];

// The IME comparison deliberately installed the original SDK from run
// 52736797295 (22c2184). The other five captures used 52745073920 (36eb1a6).
// Each archive has exactly one admissible SDK and compressed mobile runtime.
function archivedBuild(int $id): array
{
    ensure(isset(SNAPSHOTS[$id]), 'Unrecognized capture');
    return $id === 18241320068 ? [
        '6d1797a1867df6b3a0cddbac5b076bdcefaa2bc431bbd46e3c93f9df25c14bd8',
        '24e1668177c898feb2fd1cced59ec57d8b567fdfd8cfebee97a227efd3e540ff',
    ] : [
        '4f3873337e1681c4097ffd2ef55032f48ef4ec55a532e72b70811ecf40f1b6f6',
        'c5e2f877b41398c279059425c5c245da11429396d43774bc9e833f7aeea935fb',
    ];
}

function archivedPicker(string $dir, object $row): array
{
    $inputs = readJson("$dir/inputs.json");
    ensure(rcExactMap($inputs, [
        'hostSha256' => '6a9835b93e71979406699de49df9af1cbf334b948e06970d83b2b017ad2bd818',
        'filesSha256' => '84a62db8e386e767db932ed6dce0b8ea7dd286aee500f25d1dbd50e13613e7a9',
        'probeSha256' => hash_file('sha256', ROOT . '/tests/linux-documents.php'),
        'rowsSha256' => hash_file('sha256', ROOT . '/tests/document-rows.php'),
        'pointerSha256' => hash_file('sha256', ROOT . '/tests/x11/src/main.rs'),
        'appSha256' => hash_file('sha256', ROOT . '/tests/runtime/plugin-extensions/app.php'),
    ]) && hash_file('sha256', "$dir.log") === $row->commands[0]->stdoutSha256, 'Different document driver or log');
    $result = verifyDocumentScreens($dir);
    ensure(count($result['labels']) === 14 && count($result['selection']) === 4, 'Incomplete picker observations');
    return ['responses' => 14, 'selection' => $result['selection']];
}

function archivedKeyboard(string $dir, object $apk, object $session): array
{
    rcInstalledCase($session->cases->features, $apk);
    ensure($session->cases->features->testSha256 === 'cb132cb246930b9b682d17ea518fb734b11b1e1a35fee4121234efdd58e5b43b'
        && $apk->entrySha256 === hash_file('sha256', ROOT . '/tests/runtime/android-features/app.php'), 'Different IME app');
    $folder = "$dir/features";
    $input = readJson("$folder/input.json");
    $timeline = array_map(static fn($i) => readJson("$folder/focus-$i.json"), [0, 1, 2]);
    verifyKeyboardTimeline($input, $timeline);
    $report = readJson("$folder/hand-off.json");
    // The historical upload has counts, not the callback payloads.
    $events = $report->editors->events;
    ensure($report->editors->status === 'PASS' && $report->plots->status === 'PASS'
        && $events->{'code-change'} === 6 && $events->{'rich-change'} === 6 && $events->{'term-input'} === 7
        && $events->reset === 1 && $events->rewritten === 1 && $report->plots->events->emoji === 1, 'Wrong callback count');
    $chart = readJson("$folder/custom.json");
    $shapes = readJson("$folder/shapes.json");
    $diff = readJson("$folder/diff.json");
    foreach (['plots', 'custom', 'editors'] as $key) {
        $file = "$folder/$key.png";
        ensure(array_slice(getimagesize($file), 0, 3) === [540, 1200, IMAGETYPE_PNG], 'Different IME frame');
        $rgb[$key] = output(['convert', $file, '-depth', '8', 'rgb:-']);
    }
    $plots = androidPlotBars($rgb['plots'], $chart->origin);
    $custom = androidPlotBars($rgb['custom'], $chart->origin);
    verifyPlotValues($chart, $shapes, $diff, $plots, $custom);
    verifyComponentPixels($rgb['plots'], $rgb['editors'], $shapes, $input, $diff);
    return compact('plots', 'custom', 'timeline', 'events') + ['revision' => $input->revision];
}

function archivedIntents(string $dir, object $apk, object $session, int $id, int $trial): array
{
    $original = in_array($id, [18250126250, 18252477272], true);
    $stalled = $id === 18250431435;
    $failed = $stalled || ($id === 18252477272 && $trial === 3);
    $case = $session->cases->intents;
    $provider = $session->cases->providers;
    rcInstalledCase($provider, $apk);
    ensure($case->apkSha256 === $apk->apkSha256 && $case->logSha256 === hash_file('sha256', "$dir/intents/test.log")
        && $provider->logSha256 === hash_file('sha256', "$dir/providers/test.log")
        && file_get_contents("$dir/intents/crashes.txt") === '' && file_get_contents("$dir/providers/crashes.txt") === ''
        && $case->status === ($failed ? 'FAIL' : 'PASS') && $case->exit === (int) $failed
        && file_exists("$dir/intents/failure.png") === $failed, 'Different Android outcome');
    if (!$failed) rcInstalledCase($case, $apk);
    if ($original) {
        ensure($case->testSha256 === '70ca5eaaf222c87a79f49931ce0e31230fba0719c67f26fbc4e61e82f3630de7'
            && $provider->testSha256 === 'ea97d1dbc064e2518e9a6c968daabf4f6b5b02d25f6e04d2d8f74838ff16be88',
            'Different baseline');
        if ($failed) {
            ensure($case->logSha256 === 'c540304271d853581d11a9330c4a08f70dade46fc575eeca35aead50cd10083a'
                && str_ends_with(trim(file_get_contents("$dir/intents/test.log")), 'surface: Checking info...'),
                'Unexpected baseline failure');
        }
        [, $text] = intentFrame("$dir/intents/selected.png");
        ensure(preg_match('/\bSurface Probe 555-?0100\b/', $text) === 1, 'No PHP contact readback');
        return ['baseline' => $case->status, 'provider' => $provider->status, 'log' => $case->logSha256];
    }
    ensure($provider->testSha256 === hash_file('sha256', ROOT . '/tests/android-providers.php'), 'Different provider');
    if (!$stalled) {
        ensure($case->testSha256 === hash_file('sha256', ROOT . '/tests/android-intents.php'), 'Different intent driver');
        $result = verifyIntentScreens($dir);
        ensure($result['history']['Event']['outcome'] === 'account-required', 'Unexpected system result');
        return $result;
    }
    ensure($case->testSha256 === '3ece362876ddfed5868166bf82f491e98a9b7b1206d2a77582e6894fa5f960aa'
        && str_ends_with(trim(file_get_contents("$dir/intents/test.log")), 'surface: Timed out: Stable Contact handler and contents')
        && !file_exists("$dir/intents/selected.png") && !file_exists("$dir/intents/Contact-result.png"), 'Unexpected timeout');
    $history = readJson("$dir/intents/Contact.json");
    ensure(is_array($history) && array_is_list($history) && count($history) > 1 && count($history) <= 64
        && count(glob("$dir/intents/Contact-*.png")) === count($history), 'Incomplete timeout history');
    $sheets = 0;
    foreach ($history as $i => $sample) {
        $path = "$dir/intents/Contact-$i.png";
        $pin = hash_file('sha256', $path);
        ensure($pin === $sample->sha256 && $sample->ready === false, 'Changed historical frame');
        [, $text] = $full[$pin] ??= intentFrame($path);
        [, $sheet] = $sliced[$pin] ??= intentFrame($path, true);
        if ($sample->before === $sample->after && intentActivity($sample->before, 'Contact')
            && str_contains($text, 'Pending') && !str_contains($sheet, 'Pending')
            && preg_match('/\bAdd to contacts\b.*\bSurface\b.*\bProbe\b.*\b555-?0100\b/', $sheet)) ++$sheets;
    }
    ensure($sheets > 0, 'Missing compact editor over Pending');
    $event = readJson("$dir/providers/calendar.json");
    foreach (['editor', 'closed', 'Save', 'confirmed'] as $key) $frames[$key] = intentFrame("$dir/providers/$key.png");
    verifyLocalCalendar($event, $frames, file_get_contents("$dir/providers/test.log"));
    return ['timeout' => $case->logSha256, 'samples' => count($history), 'sheets' => $sheets, 'local' => $event];
}

umask(0077);
ensure($argc === 3 && verifiedBuildSource(ROOT, $argv[1], true)->sha === $argv[1]
    && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN')
    && array_column(json_decode(output(['ip', '-j', 'link']), true, flags: JSON_THROW_ON_ERROR), 'ifname') === ['lo']
    && trim(output(['ip', 'route'])) === '', 'Expected a clean, isolated source checkout');
$errors = [];
$rate = new RcStream();
foreach (SNAPSHOTS as $id => [$key, $digest]) {
    [$sdk, $runtime] = archivedBuild($id);
    $zip = "$argv[2]/$id.zip";
    ensure(!is_link($zip) && filesize($zip) < (8 << 20) && $rate->digest($zip) === $digest, "Different original: $id");
    $root = temporary(sys_get_temp_dir(), 'capture-');
    try {
        rcUnpack($zip, "$root/data", null, new RcStream(1));
        $files = rcInventory("$root/data", $rate);
        echo "Archive $id $digest: ", count($files), " files\n";
        foreach ([1, 2, 3] as $trial) {
            try {
                $folder = "$root/data/$trial";
                $profile = readJson("$folder/results.json");
                $row = $profile->tests->{"profile/$key"};
                $dir = "$folder/profiles/$key";
                $failed = $id === 18250431435 || ($id === 18252477272 && $trial === 3);
                ensure($profile->tests->install->status === 'PASS' && $profile->tests->install->plugins === 84
                    && $profile->version === '1.0.0-rc.6' && $row->status === ($failed ? 'FAIL' : 'PASS'),
                    'Unexpected installed profile');
                ensure($profile->sdkSha256 === $sdk, "Different installed SDK for $id");
                foreach ($files as $path => $hash) {
                    if (str_starts_with($path, "$trial/profiles/$key/") && !str_ends_with($path, '/features/hand-off.json')) {
                        ensure($row->evidence->{substr($path, strlen("$trial/profiles/"))} === $hash, "Wrong evidence: $path");
                    }
                }
                if ($key === 'documents') {
                    $result = archivedPicker($dir, $row);
                } else {
                    $build = "$folder/profiles/android-plugins-build.json";
                    $session = readJson("$dir/results.json");
                    ensure($session->host === $profile->host && $profile->tests->{'profile/android-plugins-build'}->manifestSha256
                        === hash_file('sha256', $build), 'Different Android manifest');
                    $keyName = $key === 'android-plugins-main' ? 'intents' : 'features';
                    $apk = readJson($build)->$keyName;
                    ensure($apk->compressedRuntimeSha256 === $runtime && $apk->versionName === $profile->version,
                        "Different mobile runtime for $id");
                    $result = $keyName === 'intents' ? archivedIntents($dir, $apk, $session, $id, $trial)
                        : archivedKeyboard($dir, $apk, $session);
                }
                echo "Verified $id/$trial ", json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
            } catch (Throwable $e) {
                $errors[] = "$id/$trial " . basename($e->getFile()) . ':' . $e->getLine() . ' ' . $e->getMessage();
                echo "FAIL ", end($errors), "\n";
            }
        }
    } finally {
        removeTree($root);
    }
}
ensure(!$errors, implode("\n", $errors));
echo "PASS archived observations: three GTK, three keyboard, twelve calendar trials including four recorded failures\n";
