<?php

declare(strict_types=1);

require_once ROOT . '/tests/android-media.php';

// Only inspect data files. In particular, the application and the audio
// recording stay on the disposable runner and never enter an observer ZIP.
function mediaMembers(string $os): array
{
    ensure(in_array($os, ['android', 'ios'], true), 'Unknown media target');
    $names = ['input.json', 'media.json', 'sample.jpg', 'results.json'];
    if ($os === 'android') {
        array_push($names, 'installed.json', 'audio.json', 'background.json');
        foreach (array_keys(MEDIA_ACTIONS) as $i) {
            if ($i) $names[] = "button-$i.json";
        }
        foreach (['Deny', 'Allow'] as $name) {
            array_push($names, "permission-$name.json", "permission-$name.png");
        }
        foreach (array_keys(MEDIA_PAGES) as $i) {
            array_push($names, "preview-$i-history.json", "preview-$i.json", "preview-$i.png", "preview-$i-prior.png");
        }
    }
    sort($names, SORT_STRING);
    return $names;
}

function verifyMediaAudio(object $result, array $rows, object $audio, object $background): void
{
    $stream = $audio->stream;
    $saved = $rows[6]->result;
    ensure(is_string($result->pid) && preg_match('/^[1-9]\d*$/D', $result->pid)
        && $result->pid === $background->pid && $background->state === 'state=STOPPED'
        && $background->files === [$saved->file] && $rows[14]->files === $background->files
        && $audio->sha256 === $saved->sha256 && $audio->bytes === $saved->bytes
        && $stream->codec_name === 'aac' && $stream->codec_type === 'audio'
        && $stream->sample_rate === '44100' && $stream->channels === 1
        && is_string($stream->nb_frames) && ctype_digit($stream->nb_frames) && (int) $stream->nb_frames > 30
        && is_string($stream->duration) && is_numeric($stream->duration) && (float) $stream->duration >= 1
        && is_int($audio->samples) && $audio->samples >= 44100
        && abs($audio->samples - (int) $stream->nb_frames * 1024) <= 2048
        && abs($audio->samples - (float) $stream->duration * 44100) <= 2048
        && $result->crashes === '' && $result->actions === MEDIA_ACTIONS
        && testReportJson([$result->audio, $result->background]) === testReportJson([$audio, $background]),
        'Wrong recorder process, lifecycle or decoded audio');
}

function verifyMediaPreview(array $sheet, array $history, string $raw, string $prior, int $n): array
{
    ensure(array_is_list($history) && count($history) >= 2 && count($history) <= 60
        && hash('sha256', $raw) === $sheet['sha256'] && hash('sha256', $prior) === $sheet['prior']
        && isset(MEDIA_PAGES[$n]), 'Missing PDF preview');
    $box = mediaPreviewPage($sheet['foreground'], $sheet['items']);
    foreach ([$prior, $raw] as $bytes) {
        ensure(array_slice(getimagesizefromstring($bytes), 0, 3) === [1080, 2400, IMAGETYPE_PNG], 'Invalid print capture');
        $image = imagecreatefromstring($bytes);
        ensure($box !== null && $box === $sheet['box'] && $sheet['ink'] !== null
            && mediaPreviewInk($image, $box, $n) === $sheet['ink']
            && mediaPreviewInk($image, $box, 27 - $n) === null, 'Wrong PDF page or stale text');
        unset($image);
    }
    $previous = null;
    foreach ($history as $i => $sample) {
        $frame = mediaPreviewPage($sample['foreground'], $sample['items']);
        ensure($frame === $sample['box'] && ($frame !== null || $sample['ink'] === null), 'Unexpected spooler window');
        $ready = $previous !== null && $sample['ink'] !== null && $sample['ink'] === $previous['ink']
            && $frame === $previous['box'] && $previous['foreground'] === $sample['foreground'];
        ensure($ready === $sample['ready'] && $ready === ($i === count($history) - 1), 'Unstable or repeated print action');
        $previous = $sample;
    }
    $sha = $sheet['sha256'];
    $previousSha = $sheet['prior'];
    unset($sheet['sha256'], $sheet['prior'], $previous['ready']);
    ensure($sheet === $previous, 'Unrelated final print capture');
    return ['image' => $sha, 'prior' => $previousSha, 'ink' => array_sum($sheet['ink']), 'samples' => count($history)];
}

function verifyMediaActions(string $dir, object $result, array $rows, array $files): array
{
    checkMediaRows($rows);
    $installed = readJson("$dir/installed.json");
    ensure(count($rows) === count(MEDIA_ACTIONS) && $installed->sha256 === $result->apk && rcHash($result->apk)
        && $installed->package === MEDIA_APP && $installed->versionName === '2.3.1'
        && $installed->versionCode === androidVersionCode('2.3.1') && $installed->versionPinned === true,
        'Incomplete media session or wrong installed APK');
    foreach (MEDIA_ACTIONS as $i => $name) {
        if (!$i) continue;
        $control = (array) readJson("$dir/button-$i.json");
        ensure($control['package'] === MEDIA_APP && $control['class'] === 'android.widget.Button'
            && $control['clickable'] === 'true' && $control['enabled'] === 'true'
            && in_array($name, [$control['text'], $control['content-desc']], true), "Different media action: $i");
    }
    foreach (['Deny' => 'deny', 'Allow' => 'allow_foreground_only'] as $name => $id) {
        $control = (array) readJson("$dir/permission-$name.json");
        ensure(in_array($control['package'], ['com.android.permissioncontroller', 'com.google.android.permissioncontroller'], true)
            && $control['resource-id'] === "com.android.permissioncontroller:id/permission_{$id}_button"
            && $control['enabled'] === 'true' && $control['clickable'] === 'true'
            && array_slice(getimagesize("$dir/permission-$name.png"), 0, 3) === [1080, 2400, IMAGETYPE_PNG],
            "Invalid system permission dialog: $name");
    }
    ensure($files['permission-Deny.png'] !== $files['permission-Allow.png'], 'Reused permission sheet');
    $audio = readJson("$dir/audio.json");
    $background = readJson("$dir/background.json");
    verifyMediaAudio($result, $rows, $audio, $background);
    $cancelled = [];
    foreach (array_keys(MEDIA_PAGES) as $index) {
        $prefix = "$dir/preview-$index";
        $sheet = json_decode(file_get_contents("$prefix.json"), true, flags: JSON_THROW_ON_ERROR);
        $history = json_decode(file_get_contents("$prefix-history.json"), true, flags: JSON_THROW_ON_ERROR);
        $cancelled[] = ['document' => $rows[$index]->result->document]
            + verifyMediaPreview($sheet, $history, file_get_contents("$prefix.png"), file_get_contents("$prefix-prior.png"), $index);
    }
    return ['apk' => $result->apk, 'callbacks' => count($rows), 'audio' => $audio, 'background' => $background,
        'cancelled' => $cancelled, 'crashes' => $result->crashes];
}

function verifyMediaLog(string $os, string $log, string $result, string $entry, ?object $audio): void
{
    // Most of the log is compiler output. Retain just the timestamped
    // observations, without allocating an array of every build line.
    $pattern = '/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{7}Z) '
        . '((?:Verified 50 installed Composer ZIPs;|Android (?:callback|preview) |'
        . 'PASS (?:android: invalid JPEG|ios: invalid JPEG|Android: AAC |Android media: |iOS simulator: ))[^\r\n]*)\r?$/m';
    ensure(preg_match_all($pattern, $log, $matches) !== false, 'Cannot parse media log');
    [, $timestamps, $events] = $matches;
    $ordered = $timestamps;
    sort($ordered, SORT_STRING);
    ensure($ordered === $timestamps, 'Out-of-order media timestamps');
    $expected = ["Verified 50 installed Composer ZIPs; entry SHA-256 $entry"];
    if ($os === 'android') $expected[] = 'Android callback 0: Crops';
    $expected[] = "PASS $os: invalid JPEG, 8 bounds rejections, 8 EXIF orientations, 7648 decoded pixels";
    if ($os === 'android') {
        foreach (MEDIA_ACTIONS as $index => $name) {
            if (!$index) continue;
            if ($name === 'Print') $expected[] = "Android preview $index: one rendered page, stable text layout, BACK only";
            $expected[] = "Android callback $index: $name";
            if ($name === 'Stop') {
                $frames = $audio->stream->nb_frames;
                $expected[] = "PASS Android: AAC mono 44100 Hz, $frames frames. Emulator input only.";
            }
        }
        $expected[] = "PASS Android media: $result";
    } else {
        $expected[] = "PASS iOS simulator: $result";
    }
    ensure($events === $expected, 'Different application, callbacks or media report in producer log');
}

function verifyMediaFiles(string $dir, string $os, array $identity, array $packages, array $files, string $log): array
{
    ensure(array_keys($files) === mediaMembers($os) && count($packages) === 50, 'Unexpected media inventory');
    foreach ($files as $path => $sha) {
        $file = "$dir/$path";
        ensure(realpath($file) === $file && filesize($file) > 0 && filesize($file) < (2 << 20)
            && hash_file('sha256', $file) === $sha, "Different media capture: $path");
    }
    $input = readJson("$dir/input.json");
    $result = readJson("$dir/results.json");
    $rows = readJson("$dir/media.json");
    $images = mediaCheckInput($dir, $os, $rows, $identity);
    $fields = $os === 'android' ? ['images', 'audio', 'background', 'pid', 'crashes', 'input', 'observations', 'apk', 'actions']
        : ['images', 'input', 'observations'];
    ensure(array_keys((array) $result) === $fields && (array) $input->packages === $packages
        && $result->input === $files['input.json']
        && $result->observations === $files['media.json'] && (array) $result->images === $images
        && count($rows) === ($os === 'android' ? count(MEDIA_ACTIONS) : 1), 'Different media project or observations');
    $observed = $os === 'android' ? verifyMediaActions($dir, $result, $rows, $files) : [];
    verifyMediaLog($os, $log, $files['results.json'], $input->sources->{'tests/runtime/mobile-media/app.php'}, $result->audio ?? null);
    return ['images' => $images] + $observed;
}

function mediaProof(HostedBuild $build, string $os, string $root, object $split, object $mobile): array
{
    $job = $mobile->job;
    $name = "media-$os-$job->run_attempt";
    [$proof, $dir, $log] = secondaryInput($build, 'plugins', $job->name, $name, $root);
    ensure($proof->job == $job && $proof->run === $mobile->run && $proof->run === $split->run
        && $proof->workflow === $mobile->workflow && $proof->workflow === $split->workflow
        && $proof->artifact->id !== $mobile->artifact->id, 'Different mobile execution');
    $catalogs = [];
    foreach (['catalog', 'extra'] as $group) {
        $catalogs[$group] = $split->files->{"$group/catalog.json"};
    }
    $packages = [];
    foreach (readJson("$root/split/extra/catalog.json")->packages as $slug => $entry) {
        $packages[basename($slug)] = $entry->sha256;
    }
    $identity = ['commit' => $build->source->sha, 'run' => $proof->run, 'catalogs' => $catalogs];
    $result = verifyMediaFiles($dir, $os, $identity, $packages, (array) $proof->files, $log);
    return compact('proof', 'result');
}
