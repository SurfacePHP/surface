<?php

declare(strict_types=1);

require_once ROOT . '/tests/document-rows.php';
require_once ROOT . '/tests/ocr.php';

// Expected public Files API responses in the disposable GTK app. The two
// "multiple" results with two files must surround the two native refusals.
function documentResults(): array
{
    return [
        'stream-cancel' => ['stream', 'result', 'Cancelled'],
        'stream' => ['stream', 'result', 'Stream and close verified'],
        'large-stream' => ['stream', 'result', 'Large stream verified'],
        'wrong-type' => ['stream', 'error', 'Selected file does not match the requested MIME type.', 'does not match'],
        'stream-retry' => ['stream', 'result', 'Stream and close verified'],
        'cancel' => ['multiple', 'result', 'Cancelled'],
        'single' => ['single', 'result', 'Alpha verified'],
        'partial' => ['multiple', 'result', 'Unexpected selection'],
        'multi' => ['multiple', 'result', 'Both documents verified'],
        'limit' => ['limit', 'error', 'Too many documents selected.', 'Too many documents'],
        'total' => ['multiple', 'error', 'Select regular files totalling at most 1 MiB.', 'at most 1 MiB'],
        'retry' => ['multiple', 'result', 'Both documents verified'],
        'target' => ['text', 'error', 'The desktop mail composer does not report a selected share target', 'does not report'],
        'recording' => ['observe', 'error', 'recording events require Android 15 or iOS', 'recording events require'],
    ];
}

function expectedDocumentLog(): string
{
    $files = [hash('sha256', "Surface Alpha\n"), hash('sha256', "Surface Bravo\n")];
    $events = [];
    foreach (documentResults() as $case => $row) {
        [$action, $type, $value] = $row;
        $events[] = ['event' => 'action', 'value' => $action];
        if (in_array($case, ['partial', 'multi', 'retry'], true)) {
            $events[] = ['event' => 'documents', 'value' => $case === 'partial' ? [$files[0]] : $files];
        }
        $events[] = ['event' => $type, 'value' => $value];
    }
    return implode('', array_map(static fn($row) => json_encode($row, JSON_THROW_ON_ERROR) . "\n", $events));
}

function verifyDocumentLog(string $log): array
{
    ensure(substr_count($log, "\n") === 31 && $log === expectedDocumentLog(), 'Wrong document contents, callbacks or error response');
    foreach (documentResults() as $case => $row) $labels[$case] = $row[3] ?? $row[2];
    return $labels;
}

function verifyDocumentHistory(array $history, array $labels, string $case): array
{
    ensure(array_is_list($history) && count($history) >= 2 && count($history) <= 64
        && array_is_list($labels) && count($labels) <= 512 && $labels
        && array_all($labels, static fn($label) => is_array($label) && is_string($label['text'] ?? null)
            && array_all(['x','y','width','height'], static fn($k) => is_int($label[$k] ?? null)
                && $label[$k] >= 0 && $label[$k] < 1920)), 'Missing picker rows or labels');
    $previous = null;
    foreach ($history as $i => $rows) {
        if ($rows !== null) {
            ensure(is_array($rows) && array_keys($rows) === ['alpha', 'bravo']
                && array_all($rows, static fn($xy) => is_array($xy) && array_keys($xy) === [0, 1]
                    && is_int($xy[0]) && is_int($xy[1]) && $xy[0] > 0 && $xy[1] > 0)
                && abs($rows['alpha'][1] - $rows['bravo'][1]) >= 16, 'Ambiguous document row');
        }
        ensure(($rows !== null && $rows === $previous) === ($i === array_key_last($history)), 'Wrong first stable document list');
        $previous = $rows;
    }
    ensure(documentRows($labels, $case) === $previous, 'Wrong folder or missing document');
    return $previous;
}

function verifyDocumentSelection(array $samples, string $digest, array $measured): void
{
    ensure(array_is_list($samples) && $samples && count($samples) <= 64, 'Missing selection history');
    foreach ($samples as $i => $row) {
        ensure(is_object($row) && is_object($row->counts ?? null) && is_string($row->sha256 ?? null), 'Invalid selection sample');
        $counts = (array) $row->counts;
        ensure(rcHash($row->sha256) && array_keys($counts) === ['alpha', 'bravo', 'below']
            && array_all($counts, static fn($n) => is_int($n) && $n >= 0 && $n <= 448)
            && documentsSelected($counts) === ($i === array_key_last($samples)), 'Wrong GTK selection state');
    }
    ensure($row->sha256 === $digest && $measured === $counts, 'Selection pixels differ from final observation');
}

function pickerScreen(string $path): array
{
    [$width, $height, $type] = getimagesize($path);
    ensure($type === IMAGETYPE_PNG && $width >= 320 && $width <= 1920 && $height >= 200 && $height <= 1200,
        'Unexpected document screenshot');
    return [$width, $height];
}

function verifyPickerScreens(string $folder, string $temp, string $case): array
{
    $stem = "$folder/$case";
    $read = static fn($part) => json_decode(file_get_contents("$stem-$part.json"), true, flags: JSON_THROW_ON_ERROR);
    $history = $read('rows');
    $rows = verifyDocumentHistory($history, $read('labels'), $case);
    $frame = "$stem-folder.png";
    [$w, $h] = pickerScreen($frame);
    ensure([$w, $h] === pickerScreen("$stem-selection.png"), 'Picker size changed');
    $coords = documentRows(words($frame), $case);
    if (!$coords) {
        run(['convert', $frame, '-resize', '200%', "$temp/scaled.png"]);
        $words = words("$temp/scaled.png", 6);
        foreach ($words as $i => $word) {
            foreach (['x', 'y', 'width', 'height'] as $key) {
                $words[$i][$key] = intdiv($word[$key], 2);
            }
        }
        $coords = documentRows($words, $case);
    }
    foreach ($rows as $name => [$x, $y]) {
        ensure($coords && abs($coords[$name][0] - $x) <= 6 && abs($coords[$name][1] - $y) <= 4
            && $x < $w / 2, "Document position not confirmed: $case/$name");
    }
    foreach (['folder', 'selection'] as $phase) {
        $rgb = output(['convert', "$stem-$phase.png", '-alpha', 'off', '-depth', '8', 'rgb:-']);
        $counts[$phase] = documentHighlights($rgb, $w, $h, $rows);
    }
    ensure(!documentsSelected($counts['folder']) && $counts['folder']['below'] === 0, 'Unexpected selection before Ctrl+A');
    $samples = readJson("$stem-selection.json");
    verifyDocumentSelection($samples, hash_file('sha256', "$stem-selection.png"), $counts['selection']);
    return compact('rows', 'counts') + ['lists' => count($history), 'selections' => count($samples)];
}

function verifyDocumentScreens(string $folder): array
{
    $labels = verifyDocumentLog(file_get_contents("$folder/documents.jsonl"));
    $temp = temporary(sys_get_temp_dir(), 'surface-picker-');
    try {
        foreach (['multi', 'limit', 'total', 'retry'] as $case) {
            $selection[$case] = verifyPickerScreens($folder, $temp, $case);
        }
        foreach ($labels as $case => $label) {
            $path = "$folder/$case.png";
            pickerScreen($path);
            foreach ([
                [11, '-colorspace', 'gray', '-threshold', '65%', '-negate', '-resize', '200%'],
                [6, '-resize', '300%', '-negate'],
                [11, '-colorspace', 'gray', '-morphology', 'TopHat', 'Disk:3', '-negate', '-resize', '300%'],
            ] as $options) {
                $psm = array_shift($options);
                run(['convert', $path, ...$options, "$temp/status.png"]);
                $text = textOf(words("$temp/status.png", $psm));
                if (stripos(str_replace(' ', '', $text), str_replace(' ', '', $label)) !== false) {
                    continue 2;
                }
            }
            throw new RuntimeException("Missing visible document response: $case");
        }
    } finally {
        removeTree($temp);
    }
    $log = file_get_contents("$folder.log");
    $last = -1;
    foreach ($labels as $case => $label) {
        $line = "\n$case: $label\n";
        ensure(substr_count($log, $line) === 1 && strpos($log, $line) > $last, "Missing GTK result: $case");
        $last = strpos($log, $line);
    }
    $complete = "Streaming, single, multi-selection, cancellation, limits, retry and desktop limitations passed\n";
    ensure(substr_count($log, $complete) === 1 && strpos($log, $complete) > $last && !str_contains($log, 'surface: '),
        'Missing late callback check');
    return compact('labels', 'selection');
}

function documentProof(HostedBuild $build, string $root, object $producer, object $profile): array
{
    $name = "document-picker-{$producer->job->run_attempt}";
    [$proof, $folder] = secondaryInput($build, 'profiles', 'public-kit (plugins)', $name, $root);
    $row = $profile->tests->{'profile/documents'};
    $base = '/home/runner/work/surface/surface';
    ensure($proof->job == $producer->job && $row->level === 'runtime'
        && $row->packages === ['files', 'haptics', 'screenshots', 'share']
        && array_column($row->commands, 'argv') === [['bash', "$base/tests/loopback-only.sh", '/usr/bin/php8.5',
            "$base/tests/linux-documents.php", '--build', "$base/observations/profiles/profiles/documents"]]
        && $row->commands[0]->cwd === $base && $row->commands[0]->timeoutSeconds === 360
        && $row->commands[0]->log === 'profiles/documents.log', 'Unexpected document profile');
    $files = (array) $row->evidence;
    unset($files['documents/app.log'], $files['documents/xwayland.log']);
    $files['documents.log'] = $row->commands[0]->stdoutSha256;
    ensure(rcExactMap($proof->files, $files), 'Different document observations');
    return compact('proof') + verifyDocumentCapture($folder, "$root/linux-sdk/data/release/surface-sdk-linux-x64.zip");
}

function verifyDocumentCapture(string $folder, string $archive): array
{
    $inputs = readJson("$folder/documents/inputs.json");
    $sdk = apkFile($archive);
    try {
        $assets = json_decode($sdk->getFromName('plugin-assets.json'), true, flags: JSON_THROW_ON_ERROR);
        ensure(rcExactMap($inputs, ['hostSha256' => rcMember($sdk, 'surface-core.bin'),
            'filesSha256' => $assets['linux/libsurface_plugin_files.so'],
            'probeSha256' => hash_file('sha256', ROOT . '/tests/linux-documents.php'),
            'rowsSha256' => hash_file('sha256', ROOT . '/tests/document-rows.php'),
            'pointerSha256' => hash_file('sha256', ROOT . '/tests/x11/src/main.rs'),
            'appSha256' => hash_file('sha256', ROOT . '/tests/runtime/plugin-extensions/app.php')]), 'Different GTK app or SDK');
    } finally {
        $sdk->close();
    }
    $result = verifyDocumentScreens("$folder/documents");
    echo "GTK: 14 responses, 31 log entries, four selections verified against the picker and standalone app\n";
    return compact('inputs', 'result');
}
