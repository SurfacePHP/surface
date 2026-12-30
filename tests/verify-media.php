<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/verify-build.php';

// Import as in the plugins observer. Nothing in the downloaded application
// or the producing job's PHP environment is available here.
(static function (): void {
    require_once ROOT . '/scripts/verify-media.php';
})();
require __DIR__ . '/media-fixtures.php';

function rejectMedia(Closure $trial, string $reason): void
{
    try {
        $trial();
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), $reason), $error->getMessage());
        return;
    }
    throw new RuntimeException("Accepted altered media evidence: $reason");
}

function fixtureMediaLog(array $lines): string
{
    return implode('', array_map(static fn($line) => "2026-12-30T06:30:40.1234567Z $line\r\n", $lines));
}

$dir = temporary(realpath(sys_get_temp_dir()), 'check-media-');
register_shutdown_function(static fn() => removeTree($dir));
$identity = [
    'commit' => str_repeat('c', 40),
    'run' => 135,
    'catalogs' => ['catalog' => str_repeat('2', 64), 'extra' => str_repeat('3', 64)],
];
$packages = [];
foreach (inTreePlugins() as $slug => $version) {
    $packages[$slug] = hash('sha256', "$slug/$version");
}
$sources = [];
foreach (MEDIA_FILES as $path) {
    $sources[$path] = hash_file('sha256', ROOT . "/$path");
}
$entry = $sources['tests/runtime/mobile-media/app.php'];
$input =
    ['target' => 'ios', 'sources' => $sources, 'packages' => $packages]
    + $identity
    + [
        'jpeg' => hash('sha256', $jpeg),
    ];
testReport("$dir/input.json", $input);
testReport("$dir/media.json", [$crops]);
file_put_contents("$dir/sample.jpg", $jpeg);
$ios = [
    'images' => mediaCheckCrops($crops, $jpeg),
    'input' => hash_file('sha256', "$dir/input.json"),
    'observations' => hash_file('sha256', "$dir/media.json"),
];
testReport("$dir/results.json", $ios);
$inventory = rcInventory($dir, new RcStream());
$events = [
    "Verified 50 installed Composer ZIPs; entry SHA-256 $entry",
    'PASS ios: invalid JPEG, 8 bounds rejections, 8 EXIF orientations, 7648 decoded pixels',
    'PASS iOS simulator: ' . $inventory['results.json'],
];
$log = fixtureMediaLog($events);
$verify = static fn($origin, $zips, $files, $text) => verifyMediaFiles($dir, 'ios', $origin, $zips, $files, $text);
ensure($verify($identity, $packages, $inventory, $log) === ['images' => $ios['images']], 'Wrong crop summary');
foreach ([
    'commit' => str_repeat('b', 40),
    'run' => 136,
    'catalogs' => array_reverse($identity['catalogs']),
] as $k => $v) {
    rejectMedia(static fn() => $verify([$k => $v] + $identity, $packages, $inventory, $log), 'Different test inputs');
}
$otherPackages = array_replace($packages, ['pdf' => str_repeat('a', 64)]);
rejectMedia(static fn() => $verify($identity, $otherPackages, $inventory, $log), 'Different media project');
$missing = array_slice($inventory, 1);
rejectMedia(static fn() => $verify($identity, $packages, $missing, $log), 'Unexpected media inventory');
$different = $inventory;
$different['media.json'] = $different['results.json'];
rejectMedia(static fn() => $verify($identity, $packages, $different, $log), 'Different media capture');
$backwards = preg_replace('/06:30:40/', '06:31:11', $log, 1);
rejectMedia(static fn() => $verify($identity, $packages, $inventory, $backwards), 'Out-of-order media timestamps');
foreach ([
    [...$events, $events[2]],
    array_reverse($events),
    array_slice($events, 1),
    array_slice($events, 0, 2),
    [...$events, 'Android callback 1: Deny'],
] as $changed) {
    $otherLog = fixtureMediaLog($changed);
    rejectMedia(static fn() => $verify($identity, $packages, $inventory, $otherLog), 'Different application');
}
ensure(count(mediaMembers('android')) === 33 && count(mediaMembers('ios')) === 4, 'Unexpected capture inventory');
$background = (object) ['state' => 'state=STOPPED', 'files' => [$rows[6]->result->file], 'pid' => '1234'];
$audio = (object) [
    'sha256' => $rows[6]->result->sha256,
    'bytes' => $rows[6]->result->bytes,
    'stream' => (object) [
        'codec_name' => 'aac',
        'codec_type' => 'audio',
        'sample_rate' => '44100',
        'channels' => 1,
        'duration' => '2.321995',
        'nb_frames' => '100',
    ],
    'samples' => 102400,
];
$result = (object) [
    'pid' => $background->pid,
    'crashes' => '',
    'audio' => $audio,
    'background' => $background,
    'actions' => MEDIA_ACTIONS,
];
verifyMediaAudio($result, $rows, $audio, $background);
foreach ([
    static fn($r) => $r->pid = '1235',
    static fn($r) => $r->crashes = 'error',
    static fn($r) => $r->actions = array_reverse(MEDIA_ACTIONS),
    static fn($r) => $r->audio->sha256 = str_repeat('d', 64),
    static fn($r) => $r->audio->bytes++,
    static fn($r) => $r->audio->samples = 100000,
    static fn($r) => $r->audio->stream->duration = '3.2',
    static fn($r) => $r->audio->stream->nb_frames = '130',
    static fn($r) => $r->audio->stream->channels = 2,
    static fn($r) => $r->audio->stream->sample_rate = '22050',
    static fn($r) => $r->background->state = 'state=RESUMED',
    static fn($r) => $r->background->files = [],
] as $change) {
    $copy = json_decode(testReportJson((array) $result), flags: JSON_THROW_ON_ERROR);
    $change($copy);
    rejectMedia(static fn() => verifyMediaAudio($copy, $rows, $copy->audio, $copy->background), 'Wrong recorder');
}
// Place the second reference page on a full-size AVD canvas.
$canvas = imagecreatetruecolor(1080, 2400);
imagecopy($canvas, $img, 0, 0, 0, 0, 600, 850);
ob_start();
ensure(imagepng($canvas), 'Could not encode the second page');
$png = ob_get_clean();
unset($canvas);
$frame = [
    'foreground' => $focus,
    'items' => $page,
    'box' => $box,
    'ink' => mediaPreviewInk($img, $box, 14),
];
$sha = hash('sha256', $png);
$sheet = $frame + ['sha256' => $sha, 'prior' => $sha];
$history = [$frame + ['ready' => false], $frame + ['ready' => true]];
$capture = verifyMediaPreview($sheet, $history, $png, $png, 14);
ensure($capture['samples'] === 2 && $capture['ink'] > 0, 'Invalid preview fixture');
rejectMedia(static fn() => verifyMediaPreview($sheet, $history, $png, $png, 13), 'Wrong PDF');
rejectMedia(static fn() => verifyMediaPreview($sheet, $history, $png, '', 14), 'Missing PDF');
rejectMedia(static fn() => verifyMediaPreview($sheet, array_reverse($history), $png, $png, 14), 'Unstable');
rejectMedia(static fn() => verifyMediaPreview($sheet, [...$history, $history[1]], $png, $png, 14), 'Unstable');
$history[0]['foreground'] = str_replace('001', '002', $focus);
rejectMedia(static fn() => verifyMediaPreview($sheet, $history, $png, $png, 14), 'Unstable');
echo "PASS: media inputs, inventories, producer log, recorder and paired preview captures\n";
