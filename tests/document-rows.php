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
    echo "PASS: two document rows, ten partial, stale or ambiguous lists rejected\n";
}
