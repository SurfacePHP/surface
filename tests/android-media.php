<?php

declare(strict_types=1);

require_once __DIR__ . '/mobile-media.php';
require_once __DIR__ . '/android.php';
require_once __DIR__ . '/../packages/pdf/src/Pdf.php';

use Surface\Pdf\Pdf;

const MEDIA_ACTIONS = [
    'Crops',
    'Deny',
    'Allow',
    'Record',
    'Pause',
    'Resume',
    'Stop',
    'Record',
    'Discard',
    'Record',
    'Inspect',
    'Record',
    'Discard',
    'Print',
    'Print',
];

const MEDIA_PAGES = [13 => 'Surface test preview', 14 => 'Surface another preview'];

function checkMediaRows(array $rows): void
{
    ensure(
        array_is_list($rows)
        && count($rows) >= 1
        && count($rows) <= count(MEDIA_ACTIONS)
        && array_column($rows, 'name') === array_slice(MEDIA_ACTIONS, 0, count($rows)),
        'Wrong media result sequence',
    );
    $kept = [];
    $seen = [];
    foreach ($rows as $n => $row) {
        ensure(is_object($row) && !property_exists($row, 'error'), 'Error returned by media application');
        if ($n === 0) {
            continue;
        }
        ensure(
            array_keys((array) $row) === ['name', 'result', 'state', 'files']
            && is_object($row->result)
            && is_object($row->state)
            && count((array) $row->state) === 2
            && array_is_list($row->files),
            'Unexpected media result fields',
        );
        $name = $row->name;
        $state = match ($name) {
            'Record', 'Resume' => 'recording',
            'Pause' => 'paused',
            default => 'idle',
        };
        ensure($row->state->state === $state && $row->state->granted === $n >= 2, "Unexpected state for $name");
        if ($name === 'Record') {
            $new = array_values(array_diff($row->files, $kept));
            ensure(
                count($new) === 1 && preg_match('/^recording--?\d+\.m4a$/D', $new[0]) && !isset($seen[$new[0]]),
                'Missing or reused temporary file',
            );
            $current = $new[0];
            $seen[$current] = true;
        }
        $values = (array) $row->result;
        if ($name === 'Stop') {
            ensure(
                $values['file'] === $current
                && is_int($values['bytes'])
                && $values['bytes'] > 256
                && $values['bytes'] < 2097152
                && preg_match('/^[0-9a-f]{64}$/D', $values['sha256']),
                'Bad final recording',
            );
            unset($values['file'], $values['bytes'], $values['sha256']);
            $kept = [$current];
        }
        $files = $state === 'idle' ? $kept : [...$kept, $current];
        sort($files, SORT_STRING);
        $expected = match ($name) {
            'Print' => [
                'available' => true,
                'document' => hash('sha256', Pdf::text(MEDIA_PAGES[$n])),
                'outcome' => 'cancelled',
            ],
            'Deny' => ['start' => 'denied', 'permission' => false],
            'Allow' => ['permission' => true],
            'Record' => ['started' => true, 'duplicate' => 'busy'],
            'Pause' => ['paused' => true, 'duplicate' => 'invalid-state'],
            'Resume' => ['resumed' => true, 'duplicate' => 'invalid-state'],
            'Stop' => ['duplicate' => 'invalid-state'],
            'Discard' => ['active' => true, 'again' => false],
            'Inspect' => ['cancel' => false],
        };
        ensure($values === $expected && $row->files === $files, "Wrong $name effect or leftovers");
    }
}

function mediaResponse(array $previous): array
{
    $index = count($previous);
    $name = MEDIA_ACTIONS[$index];
    $rows = until(
        static function () use ($index, $previous) {
            [$status] = testProcess(
                [...ADB, 'shell', 'run-as', PACKAGE, 'test', '-s', 'files/media.json'],
                5,
                check: false,
            );
            if ($status !== 0) {
                return false;
            }
            $data = adb('exec-out', 'run-as', PACKAGE, 'cat', 'files/media.json');
            if (!str_starts_with($data, '[')) {
                return false;
            }
            $rows = json_decode($data, flags: JSON_THROW_ON_ERROR);
            ensure(
                testReportJson(array_slice($rows, 0, $index)) === testReportJson($previous),
                'Prior responses changed or process restarted',
            );
            if (count($rows) === $index) {
                return false;
            }
            ensure(count($rows) === ($index + 1), 'Duplicate callback');
            file_put_contents(ARTIFACTS . '/media.json', $data);
            ensure(!isset($rows[$index]->error), $rows[$index]->error ?? 'Native operation failed');
            checkMediaRows($rows);
            return $rows;
        },
        "Native completion: $name",
        45,
    );
    echo "Android callback $index: $name\n";
    return $rows;
}

function mediaPermission(string $id, string $name): void
{
    $node = until(
        static function () use ($id) {
            return array_find(
                nodes(),
                static fn($n) => (
                    str_ends_with($n['package'], '.permissioncontroller')
                    && basename($n['resource-id']) === $id
                    && $n['enabled'] === 'true'
                    && $n['clickable'] === 'true'
                ),
            );
        },
        'Microphone permission sheet',
        25,
    );
    testReport(ARTIFACTS . "/permission-$name.json", $node);
    capture("permission-$name");
    tapNode($node);
}

function mediaPreviewPage(string $foreground, array $items): ?array
{
    if (!preg_match(
        '~\b(com\.(?:android|google\.android)\.printspooler)/(?:\1)?\.ui\.PrintActivity\}~',
        $foreground,
        $match,
    )) {
        return null;
    }
    $nodes = [];
    $unselected = false;
    foreach ($items as $item) {
        if ($item['package'] !== $match[1]) {
            return null;
        }
        $unselected = $unselected || $item['text'] === 'Select a printer';
        $key = basename($item['resource-id']);
        if (!in_array(
            $key,
            ['destination_spinner', 'preview_page', 'page_content', 'page_number', 'print_button'],
            true,
        )) {
            continue;
        }
        if (isset($nodes[$key]) || $item['enabled'] !== 'true' || $item['resource-id'] !== "$match[1]:id/$key") {
            return null;
        }
        $nodes[$key] = $item;
    }
    // A fresh AVD shows the rendered page before a destination is selected.
    // In that state the spooler deliberately omits the submit button.
    $page = $nodes['preview_page'] ?? [];
    if (
        ($nodes['destination_spinner']['clickable'] ?? '') !== 'true'
        || (isset($nodes['print_button']) ? $nodes['print_button']['clickable'] !== 'true' : !$unselected)
        || ($page['clickable'] ?? '') !== 'true'
        || ($page['checked'] ?? '') !== 'true'
        || ($page['content-desc'] ?? '') !== 'Page 1 of 1'
        || ($nodes['page_number']['text'] ?? '') !== '1/1'
        || !preg_match('/^\[(\d+),(\d+)\]\[(\d+),(\d+)\]$/D', $nodes['page_content']['bounds'] ?? '', $box)
    ) {
        return null;
    }
    [$left, $top, $right, $bottom] = array_map('intval', array_slice($box, 1));
    return ($right - $left) >= 595 && ($bottom - $top) >= 842 ? [$left, $top, $right, $bottom] : null;
}

function mediaPreviewInk(GdImage $image, array $box, int $index): ?array
{
    [$left, $top, $right, $bottom] = $box;
    if ($left < 0 || $top < 0 || $right > imagesx($image) || $bottom > imagesy($image)) {
        return null;
    }
    // Pdf::text writes 12 pt Courier at (42, 790) on a 595 x 842 pt page.
    // Check both gaps and ink for every character, including trailing white
    // space. The second document has a longer middle word to expose stale UI.
    $scale = min(($right - $left) / 595, ($bottom - $top) / 842);
    if ($scale < 1 || $scale > 3) {
        return null;
    }
    $ink = [];
    foreach (str_split(MEDIA_PAGES[$index] . '  ') as $i => $letter) {
        $start = $left + (int) round((42 + (7.2 * $i)) * $scale);
        $end = $left + (int) round((42 + (7.2 * ($i + 1))) * $scale);
        $count = 0;
        for ($y = $top + (int) round(38 * $scale); $y <= ($top + (int) round(58 * $scale)); ++$y) {
            for ($x = $start; $x < $end; ++$x) {
                $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                if (max($color['red'], $color['green'], $color['blue']) < 155 && $color['alpha'] === 0) {
                    ++$count;
                }
            }
        }
        if ($letter === ' ' ? $count > 3 : $count < (7 * ($scale ** 2)) || $count > (45 * ($scale ** 2))) {
            return null;
        }
        $ink[] = $count;
    }
    return $ink;
}

function mediaCancelPrint(int $index): void
{
    $history = [];
    $sheet = until(
        static function () use (&$history, $index) {
            $foreground = focus();
            $items = array_values(array_filter(nodes(), static fn($node) => in_array(
                $node['package'],
                [
                    'com.android.printspooler',
                    'com.google.android.printspooler',
                    PACKAGE,
                ],
                true,
            )));
            $box = mediaPreviewPage($foreground, $items);
            $ink = $box ? mediaPreviewInk(imagecreatefrompng(capture("preview-$index")), $box, $index) : null;
            $last = $history[array_key_last($history)] ?? null;
            $ready =
                $ink !== null
                && $last
                && $last['foreground'] === $foreground
                && $last['box'] === $box
                && $last['ink'] === $ink;
            if ($ink !== null && !$ready) {
                ensure(
                    copy(ARTIFACTS . "/preview-$index.png", ARTIFACTS . "/preview-$index-prior.png"),
                    'Cannot save preceding preview',
                );
            }
            $history[] = compact('foreground', 'items', 'box', 'ink', 'ready');
            writeJson(ARTIFACTS . "/preview-$index-history.json", $history);
            return $ready ? compact('foreground', 'items', 'box', 'ink') : false;
        },
        'PDF preview on the emulator',
        30,
    );
    $sheet['sha256'] = hash_file('sha256', ARTIFACTS . "/preview-$index.png");
    $sheet['prior'] = hash_file('sha256', ARTIFACTS . "/preview-$index-prior.png");
    testReport(ARTIFACTS . "/preview-$index.json", $sheet);
    // Back is the only input sent to the print spooler. Never submit a job.
    ensure(focus() === $sheet['foreground'], 'Print window lost focus');
    pressKey('BACK');
    until(static fn() => str_contains(focus(), PACKAGE), 'Back from the print spooler', 15);
    echo "Android preview $index: one rendered page, stable text layout, BACK only\n";
}

function mediaBackground(string $kept, string $pid): array
{
    pressKey('HOME');
    $record = until(
        static function () use ($kept) {
            $state = deviceShell('dumpsys', 'activity', 'activities', PACKAGE);
            if (!str_contains(focus(), 'launcher') || !preg_match('/\b(?:mState|state)=STOPPED\b/', $state, $m)) {
                return false;
            }
            $listing = adb('exec-out', 'run-as', PACKAGE, 'ls', '-1', 'files');
            $files = array_values(array_filter(preg_split('/\R/', $listing), static fn($f) => str_ends_with(
                $f,
                '.m4a',
            )));
            return $files === [$kept] ? ['state' => $m[0], 'files' => $files] : false;
        },
        'Background discard before the PHP return callback',
        25,
    );
    deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    until(static fn() => str_contains(focus(), PACKAGE), 'Return to foreground', 15);
    ensure(deviceShell('pidof', PACKAGE) === $pid, 'Lost recording process');
    return $record + ['pid' => $pid];
}

function mediaAudio(object $row): array
{
    $name = $row->result->file;
    $raw = adb('exec-out', 'run-as', PACKAGE, 'cat', "files/$name");
    $hash = hash('sha256', $raw);
    ensure(
        strlen($raw) === $row->result->bytes && $hash === $row->result->sha256 && substr($raw, 4, 4) === 'ftyp',
        'Different recording on disk',
    );
    $path = getenv('RUNNER_TEMP') . '/surface-probe.m4a';
    ensure(
        !file_exists($path) && !is_link($path) && file_put_contents($path, $raw) === strlen($raw),
        'Cannot stage audio',
    );
    try {
        $probe = json_decode(output([
            'ffprobe',
            '-v',
            'error',
            '-show_entries',
            'stream=codec_name,codec_type,sample_rate,channels,duration,nb_frames',
            '-of',
            'json',
            $path,
        ]), flags: JSON_THROW_ON_ERROR);
        $s = $probe->streams[0];
        ensure(
            count($probe->streams) === 1
            && $s->codec_type === 'audio'
            && $s->codec_name === 'aac'
            && $s->sample_rate === '44100'
            && $s->channels === 1
            && (int) $s->nb_frames > 30
            && (float) $s->duration >= 1,
            'Expected a mono AAC stream',
        );
        $pcm = output(['ffmpeg', '-nostdin', '-v', 'error', '-xerror', '-i', $path, '-f', 's16le', 'pipe:1']);
        ensure(strlen($pcm) >= 88200 && (strlen($pcm) % 2) === 0, 'No decodable audio samples');
        echo "PASS Android: AAC mono $s->sample_rate Hz, $s->nb_frames frames. Emulator input only.\n";
        return ['sha256' => $hash, 'bytes' => strlen($raw), 'stream' => $s, 'samples' => intdiv(strlen($pcm), 2)];
    } finally {
        unlink($path);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
ensure(
    getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
    && getenv('GITHUB_REPOSITORY') === RC_REPO
    && getenv('GITHUB_EVENT_NAME') === 'push'
    && !getenv('GH_TOKEN')
    && !getenv('GITHUB_TOKEN')
    && getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
    && getenv('SURFACE_ANDROID_TEST_WORK')
    && getenv('ANDROID_SERIAL') === 'emulator-5560'
    && getenv('ADB_SERVER_PORT') === '5038'
    && !getenv('SURFACE_ANDROID_TEST_ARTIFACTS'),
    'Use a disposable hosted emulator',
);
$identity = mediaIdentity();
android(MEDIA_APP, MEDIA_REPORTS);
ensure(
    deviceShell('getprop', 'ro.kernel.qemu') === '1' && deviceShell('getprop', 'ro.build.version.sdk') === '35',
    'Wrong emulator',
);
$path = ROOT . '/dist/media.apk';
$apk = apkFile($path);
$entries = apkEntries($apk);
$prefix = 'assets/surface-app/app/project/';
foreach ([
    'app.php',
    'sample.php',
    'vendor/surfacephp/image-cropper/src/ImageCropper.php',
    'vendor/surfacephp/audio-recorder/src/AudioRecorder.php',
    'vendor/surfacephp/printing/src/Printing.php',
] as $file) {
    ensure(
        $apk->getFromIndex($entries[$prefix . $file]) === file_get_contents(getenv('RUNNER_TEMP') . "/mobile/$file"),
        "Wrong test payload: $file",
    );
}
$apk->close();
$sha256 = hash_file('sha256', $path);
ensure(str_contains(adb('install', $path), 'Success'), 'APK installation failed');
$installed = verifyInstalledVersion(
    deviceShell('dumpsys', 'package', PACKAGE),
    (object) ['id' => PACKAGE, 'versionName' => '2.3.1', 'versionCode' => androidVersionCode('2.3.1')],
);
testReport(ARTIFACTS . '/installed.json', $installed + ['sha256' => $sha256, 'package' => PACKAGE]);
launch();
try {
    $rows = mediaResponse([]);
    $images = mediaCheckInput(ARTIFACTS, 'android', $rows, $identity);
    reportMediaCrops('android', $images);
    $pid = deviceShell('pidof', PACKAGE);
    ensure(preg_match('/^[1-9]\d*$/D', $pid) === 1, 'Unknown application PID');
    for ($n = 1; $n < count(MEDIA_ACTIONS); ++$n) {
        $name = MEDIA_ACTIONS[$n];
        if ($name === 'Inspect') {
            $background = mediaBackground($recording, $pid);
            testReport(ARTIFACTS . '/background.json', $background);
        }
        until(static fn() => str_contains(focus(), PACKAGE), 'Return to media application', 15);
        ensure(deviceShell('pidof', PACKAGE) === $pid, 'Unexpected foreground process');
        $button = appButton($name);
        testReport(ARTIFACTS . "/button-$n.json", $button);
        tapNode($button);
        if ($name === 'Print') {
            mediaCancelPrint($n);
        } elseif ($name === 'Deny' || $name === 'Allow') {
            mediaPermission(
                $name === 'Deny' ? 'permission_deny_button' : 'permission_allow_foreground_only_button',
                $name,
            );
        }
        $rows = mediaResponse($rows);
        if ($name === 'Record' || $name === 'Resume') {
            // Record long enough to finalize AAC on headless emulators.
            usleep(850000);
        }
        if ($name === 'Stop') {
            $recording = $rows[$n]->result->file;
            $audio = mediaAudio($rows[$n]);
            testReport(ARTIFACTS . '/audio.json', $audio);
        }
    }
    ensure(
        hash('sha256', adb('exec-out', 'run-as', PACKAGE, 'cat', "files/$recording")) === $audio['sha256'],
        'Cancellation damaged the finalized recording',
    );
    $crashes = deviceShell('logcat', '-b', 'crash', '-d', '-v', 'raw', "--pid=$pid");
    ensure($crashes === '' && count($rows) === count(MEDIA_ACTIONS), 'Application failure');
    testReport(
        ARTIFACTS . '/results.json',
        compact('images', 'audio', 'background', 'pid', 'crashes')
        + [
            'input' => hash_file('sha256', ARTIFACTS . '/input.json'),
            'observations' => hash_file('sha256', ARTIFACTS . '/media.json'),
            'apk' => $sha256,
            'actions' => MEDIA_ACTIONS,
        ],
    );
    echo 'PASS Android media: ', hash_file('sha256', ARTIFACTS . '/results.json'), "\n";
} catch (Throwable $failure) {
    $foreground = focus();
    $items = nodes();
    $packages = array_values(array_unique(array_column($items, 'package')));
    $data = adb('exec-out', 'run-as', PACKAGE, 'cat', 'files/media.json');
    $callbacks = str_starts_with($data, '[') ? json_decode($data, flags: JSON_THROW_ON_ERROR) : [];
    testReport(ARTIFACTS . '/failure.json', compact('foreground', 'packages', 'callbacks'));
    if (
        !array_diff($packages, [
            PACKAGE,
            'com.android.printspooler',
            'com.google.android.printspooler',
            'com.android.permissioncontroller',
            'com.google.android.permissioncontroller',
        ])
        && $packages
    ) {
        capture('preview-failure');
        testReport(ARTIFACTS . '/failure-ui.json', $items);
    }
    throw $failure;
} finally {
    deviceShell('am', 'force-stop', PACKAGE);
}
