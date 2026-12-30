<?php

declare(strict_types=1);

// The GTK file picker can initially display Recent, a completion popup, or
// just the first entry of the new folder. Wait for both rows, including a
// size or type column. Never click or submit while only one row is present.
function documentRows(array $words, string $case): ?array
{
    $rows = [];
    foreach ($words as $word) {
        $name = strtolower($word['text']);
        if (!in_array($name, ['alpha', 'bravo'], true)) {
            continue;
        }
        $label = $column = false;
        foreach ($words as $next) {
            if (abs($word['y'] - $next['y']) >= $word['height'] || $next['x'] <= $word['x']) {
                continue;
            }
            $text = strtolower($next['text']);
            if ($text === $case && ($next['x'] - $word['x']) < 130) {
                $label = true;
            }
            if (in_array($text, ['text', 'bytes', 'mb'], true) && ($next['x'] - $word['x']) > 130) {
                $column = true;
            }
        }
        if ($column && $label) {
            if (isset($rows[$name])) {
                return null;
            }
            $rows[$name] = [$word['x'], $word['y']];
        }
    }
    if (!isset($rows['alpha'], $rows['bravo']) || abs($rows['bravo'][1] - $rows['alpha'][1]) < 16) {
        return null;
    }
    return ['alpha' => $rows['alpha'], 'bravo' => $rows['bravo']];
}

// Sample the space between the name and size columns in the light GTK
// theme on Xvfb. Check both rows and a blank area underneath. A hovered
// row is grey, while a selected row is blue even without keyboard focus.
function documentHighlights(string $rgb, int $width, int $height, array $rows): array
{
    ensure(
        $width >= 600
        && $height >= 200
        && strlen($rgb) === ($width * $height * 3)
        && array_keys($rows) === ['alpha', 'bravo'],
        'Wrong picker image or row names',
    );
    $rows['below'] = [0, max($rows['alpha'][1], $rows['bravo'][1]) + 36];
    $counts = [];
    foreach ($rows as $key => [, $y]) {
        ensure(is_int($y) && $y >= 3 && ($y + 3) < $height, 'Invalid picker position');
        $blue = 0;
        for ($dy = -3; $dy <= 3; ++$dy) {
            $offset = ((($y + $dy) * $width) + intdiv($width, 2)) * 3;
            for ($i = $offset; $i < ($offset + 192); $i += 3) {
                $r = ord($rgb[$i]);
                $g = ord($rgb[$i + 1]);
                $b = ord($rgb[$i + 2]);
                if ($g >= ($r + 10) && $b >= ($g + 10) && $b >= 200) {
                    ++$blue;
                }
            }
        }
        $counts[$key] = $blue;
    }
    return $counts;
}

function documentsSelected(array $counts): bool
{
    return $counts['alpha'] >= 420 && $counts['bravo'] >= 420 && $counts['below'] === 0;
}

if (realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/support.php';
    $word = static fn(string $text, int $x, int $y) => compact('text', 'x', 'y') + ['height' => 12];
    $first = [$word('Alpha', 190, 96), $word('retry', 238, 95), $word('bytes', 689, 96)];
    $second = [$word('Bravo', 190, 132), $word('retry', 238, 133), $word('Text', 738, 132)];
    $ready = ['alpha' => [190, 96], 'bravo' => [190, 132]];
    ensure(documentRows([...$second, ...$first], 'retry') === $ready, 'Missing documents');
    ensure(documentRows([...$first, ...$second], 'total') === null, 'Accepted previous folder');
    foreach ([
        [],
        $first,
        $second,
        [...$first, ...$second, ...$first],
        [...$first, $second[0], $second[1]],
        [...$first, $second[0], $second[2]],
        [...$first, $word('Bravo', 190, 96)],
        [...$first, $second[0], $second[1], $word('Text', 250, 132)],
        [...$first, $second[0], $second[1], $word('bytes', 689, 210)],
    ] as $invalid) {
        ensure(documentRows($invalid, 'retry') === null, 'Incomplete selection');
    }
    $white = str_repeat("\xff", 600 * 3);
    $blue = str_repeat("\xcf\xe0\xf5", 600);
    foreach ([[0, 0, 0], [1, 0, 0], [0, 1, 0], [1, 1, 0], [1, 1, 1]] as $mask) {
        $rgb = str_repeat($white, 200);
        foreach ([96, 132, 168] as $i => $y) {
            if ($mask[$i]) {
                $rgb = substr_replace($rgb, str_repeat($blue, 7), ($y - 3) * 1800, 7 * 1800);
            }
        }
        $counts = documentHighlights($rgb, 600, 200, $ready);
        ensure(
            array_values($counts) === array_map(static fn($bit) => $bit * 448, $mask)
            && documentsSelected($counts) === ($mask === [1, 1, 0]),
            'Wrong picker selection',
        );
    }
    echo "PASS: two document rows, ten rejected lists and five selection states\n";
}
