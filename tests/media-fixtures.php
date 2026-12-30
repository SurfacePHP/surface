<?php

declare(strict_types=1);

require_once __DIR__ . '/android-media.php';

use Surface\Pdf\Pdf;

// The observer compares pixels in display coordinates. Build independent
// examples by rotating and flipping the decoded JPEG with GD.
function fixtureCrops(string $jpeg): object
{
    $images = [];
    foreach (range(1, 8) as $orientation) {
        $bitmap = imagecreatefromstring($jpeg);
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $bitmap = imagerotate($bitmap, $angle, 0);
        }
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($bitmap, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($bitmap, IMG_FLIP_VERTICAL);
        }
        $part = imagecrop($bitmap, [
            'x' => 3,
            'y' => 5,
            'width' => imagesx($bitmap) - 6,
            'height' => imagesy($bitmap) - 10,
        ]);
        ob_start();
        ensure(imagepng($part), 'Cannot encode test crop');
        $bytes = ob_get_clean();
        $tag = "Exif\0\0II" . pack('vVvvvVvvV', 42, 8, 1, 0x112, 3, 1, $orientation, 0, 0);
        $source = "\xff\xd8\xff\xe1" . pack('n', strlen($tag) + 2) . $tag . substr($jpeg, 2);
        $images[] = (object) [
            'orientation' => $orientation,
            'input' => hash('sha256', $source),
            'bounds' => 'bounds',
            'png' => base64_encode($bytes),
        ];
    }
    return (object) ['name' => 'Crops', 'base' => hash('sha256', $jpeg), 'invalid' => 'invalid', 'images' => $images];
}

function fixtureMediaRows(object $crops): array
{
    $rows = [$crops];
    $print = [
        'available' => true,
        'document' => hash('sha256', Pdf::text('Surface test preview')),
        'outcome' => 'cancelled',
    ];
    $again = $print;
    $again['document'] = hash('sha256', Pdf::text('Surface another preview'));
    $record = ['started' => true, 'duplicate' => 'busy'];
    $cancel = ['active' => true, 'again' => false];
    $first = 'recording-101.m4a';
    $stop = ['file' => $first, 'bytes' => 512, 'sha256' => str_repeat('b', 64), 'duplicate' => 'invalid-state'];
    foreach ([
        ['Deny', ['start' => 'denied', 'permission' => false], 'idle', false, []],
        ['Allow', ['permission' => true], 'idle', true, []],
        ['Record', $record, 'recording', true, [$first]],
        ['Pause', ['paused' => true, 'duplicate' => 'invalid-state'], 'paused', true, [$first]],
        ['Resume', ['resumed' => true, 'duplicate' => 'invalid-state'], 'recording', true, [$first]],
        ['Stop', $stop, 'idle', true, [$first]],
        ['Record', $record, 'recording', true, [$first, 'recording-102.m4a']],
        ['Discard', $cancel, 'idle', true, [$first]],
        ['Record', $record, 'recording', true, [$first, 'recording-103.m4a']],
        ['Inspect', ['cancel' => false], 'idle', true, [$first]],
        ['Record', $record, 'recording', true, [$first, 'recording-104.m4a']],
        ['Discard', $cancel, 'idle', true, [$first]],
        ['Print', $print, 'idle', true, [$first]],
        ['Print', $again, 'idle', true, [$first]],
    ] as [$name, $result, $state, $granted, $files]) {
        $rows[] = (object) [
            'name' => $name,
            'result' => (object) $result,
            'state' => (object) compact('state', 'granted'),
            'files' => $files,
        ];
    }
    return $rows;
}

$node = static fn(string $id, string $text = '') => [
    'package' => 'com.android.printspooler',
    'resource-id' => "com.android.printspooler:id/$id",
    'text' => $text,
    'enabled' => 'true',
    'clickable' => 'true',
];
$page = [
    $node('destination_spinner'),
    $node('', 'Select a printer'),
    $node('preview_page') + ['checked' => 'true', 'content-desc' => 'Page 1 of 1'],
    $node('page_number', '1/1'),
    $node('page_content') + ['bounds' => '[4,6][599,848]'],
];
$button = $node('print_button');
$focus = 'mCurrentFocus=Window{001 u0 com.android.printspooler/.ui.PrintActivity}';
$box = [4, 6, 599, 848];
ensure(mediaPreviewPage($focus, $page) === $box, 'Missing page without a selected printer');
$selected = $page;
$selected[1]['text'] = 'Save as PDF';
ensure(mediaPreviewPage($focus, [...$selected, $button]) === $box, 'Missing page with a button');
ensure(mediaPreviewPage('app', $page) === null && mediaPreviewPage($focus, [$button]) === null, 'Wrong preview window');
foreach (array_keys($page) as $key) {
    $other = $page;
    unset($other[$key]);
    ensure(mediaPreviewPage($focus, $other) === null, 'Accepted an incomplete page');
}
foreach ([
    'package' => MEDIA_APP,
    'enabled' => 'false',
    'clickable' => 'false',
    'resource-id' => 'other',
] as $key => $value) {
    ensure(mediaPreviewPage($focus, [...$selected, [$key => $value] + $button]) === null, 'Wrong print control');
}
foreach (MEDIA_PAGES as $index => $text) {
    $img = imagecreatetruecolor(600, 850);
    imagefill($img, 0, 0, 0xffffff);
    ensure(mediaPreviewInk($img, $box, $index) === null, 'Accepted a blank page');
    foreach (str_split($text) as $i => $letter) {
        if ($letter !== ' ') {
            $x = 47 + (int) round(7.2 * $i);
            imagefilledrectangle($img, $x, 50, $x + 3, 57, 0);
        }
    }
    ensure(mediaPreviewInk($img, $box, $index) !== null, 'Missing document ink');
    ensure(mediaPreviewInk($img, $box, 27 - $index) === null, 'Accepted the other document');
    ensure(mediaPreviewInk($img, [4, 6, 700, 850], $index) === null, 'Accepted invalid page bounds');
}
$jpeg = mediaJpeg();
$crops = fixtureCrops($jpeg);
ensure(mediaCheckCrops($crops, $jpeg)['pixels'] === 7648, 'Incomplete reference image');
$rows = fixtureMediaRows($crops);
ensure(count($rows) === count(MEDIA_ACTIONS), 'Incomplete reference application');
foreach (range(1, count($rows)) as $count) {
    checkMediaRows(array_slice($rows, 0, $count));
}
$changes = [
    static fn($r) => $r[0]->invalid = 'success',
    static fn($r) => $r[0]->base = str_repeat('0', 64),
    static fn($r) => $r[0]->images[1]->input = $r[0]->images[2]->input,
    static fn($r) => $r[0]->images[4]->orientation = 6,
    static fn($r) => $r[0]->images[5]->bounds = 'invalid',
    static fn($r) => $r[0]->images[6]->png = $r[0]->images[4]->png,
    static fn($r) => $r[0]->images[7]->png = $r[0]->images[0]->png,
    static fn($r) => $r[0]->images[2]->png = 'not a PNG',
    static fn($r) => $r[1]->result->permission = true,
    static fn($r) => $r[2]->state->granted = false,
    static fn($r) => $r[3]->files = ['../recording-101.m4a'],
    static fn($r) => $r[4]->state->state = 'recording',
    static fn($r) => $r[5]->result->duplicate = 'busy',
    static fn($r) => $r[6]->result->bytes = 0,
    static fn($r) => $r[6]->result->file = 'recording-200.m4a',
    static fn($r) => $r[7]->files = [],
    static fn($r) => $r[8]->files = $r[7]->files,
    static fn($r) => $r[9]->files = $r[7]->files,
    static fn($r) => $r[10]->result->cancel = true,
    static fn($r) => $r[11]->error = 'unavailable',
    static fn($r) => $r[12]->result->again = true,
    static fn($r) => $r[13]->result->outcome = 'submitted',
    static fn($r) => $r[14]->result->document = str_repeat('a', 64),
    static fn($r) => $r[14]->result->document = $r[13]->result->document,
    static fn($r) => $r[14]->name = 'Record',
];
foreach ($changes as $index => $change) {
    $copy = json_decode(testReportJson($rows), flags: JSON_THROW_ON_ERROR);
    $change($copy);
    try {
        checkMediaRows($copy);
        mediaCheckCrops($copy[0], $jpeg);
    } catch (RuntimeException) {
        continue;
    }
    throw new RuntimeException("Accepted altered media fixture $index");
}
echo 'PASS: GD reference crops, 7648 pixels, 15 callback states, ', count($changes), " rejected alterations\n";
