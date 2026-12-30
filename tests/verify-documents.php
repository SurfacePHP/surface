<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';
require_once ROOT . '/scripts/verify-build.php';

function testPickerEvidence(): void
{
    $log = expectedDocumentLog();
    // The digest is from a complete two-file selection, including the single
    // document negative control, both limit errors and the second selection.
    ensure(
        hash('sha256', $log) === '35546a6924175cca83b8f1f4925e176db30c8145323f5533635a2ab4745a2abc'
        && count(verifyDocumentLog($log)) === 14,
        'Changed standalone callback contract',
    );
    $events = explode("\n", rtrim($log));
    foreach ($events as $index => $line) {
        $invalid = $events;
        unset($invalid[$index]);
        rcRefuse(fn() => verifyDocumentLog(implode("\n", $invalid) . "\n"));
        $invalid = $events;
        $invalid[$index] = $events[($index + 1) % 31];
        rcRefuse(fn() => verifyDocumentLog(implode("\n", $invalid) . "\n"));
    }
    rcRefuse(fn() => verifyDocumentLog($log . $events[30] . "\n"));
    rcRefuse(fn() => verifyDocumentLog(str_replace(
        hash('sha256', "Surface Bravo\n"),
        hash('sha256', "Surface Alpha\n"),
        $log,
    )));
    $word = static fn($text, $x, $y) => compact('text', 'x', 'y') + ['width' => 33, 'height' => 12];
    $labels = [];
    foreach (['Alpha' => 93, 'Bravo' => 125] as $name => $y) {
        $labels[] = $word($name, 193, $y);
        $labels[] = $word('retry', 231, $y);
        $labels[] = $word('bytes', 710, $y);
    }
    $rows = ['alpha' => [193, 93], 'bravo' => [193, 125]];
    $moving = ['alpha' => [190, 94], 'bravo' => [190, 126]];
    $history = [null, $moving, $rows, $rows];
    ensure(verifyDocumentHistory($history, $labels, 'retry') === $rows, 'Missing stable picker');
    foreach ([
        [],
        [$rows],
        [$rows, $moving],
        [$moving, $moving, $rows, $rows],
        [$rows, null, $rows],
        [null, null],
        [$moving, $moving],
        [['alpha' => [193, 93]], $rows, $rows],
        [['alpha' => [193, 93], 'bravo' => [193, 94]], $rows, $rows],
        [...array_fill(0, 63, null), $rows, $rows],
    ] as $bad) {
        rcRefuse(fn() => verifyDocumentHistory($bad, $labels, 'retry'));
    }
    rcRefuse(fn() => verifyDocumentHistory($history, array_slice($labels, 0, 3), 'retry'));
    rcRefuse(fn() => verifyDocumentHistory($history, $labels, 'total'));
    $digest = hash('sha256', 'final frame');
    $counts = ['alpha' => 448, 'bravo' => 448, 'below' => 0];
    $sample = static fn(array $values) => (object) [
        'sha256' => $digest,
        'counts' => (object) array_replace($counts, $values),
    ];
    $first = $sample(['bravo' => 0]);
    $final = $sample([]);
    verifyDocumentSelection([$first, $final], $digest, $counts);
    verifyDocumentSelection([$final], $digest, $counts);
    foreach ([
        [],
        [$first],
        [$final, $final],
        [$final, $first, $final],
        [$sample(['alpha' => 419])],
        [$sample(['bravo' => 419])],
        [$sample(['below' => 1])],
        [$sample(['below' => -1]), $final],
        [$sample(['alpha' => 449]), $final],
        [$sample(['bravo' => '0']), $final],
        [$sample(['extra' => 1]), $final],
        [rcChange($first, ['counts' => (object) ['bravo' => 0, 'alpha' => 448, 'below' => 0]]), $final],
        [rcChange($first, ['sha256' => 'bad']), $final],
        [...array_fill(0, 64, $first), $final],
    ] as $bad) {
        rcRefuse(fn() => verifyDocumentSelection($bad, $digest, $counts));
    }
    rcRefuse(fn() => verifyDocumentSelection([$final], hash('sha256', 'swapped'), $counts));
    rcRefuse(fn() => verifyDocumentSelection([$final], $digest, ['alpha' => 447] + $counts));
    echo "PASS: refused 64 altered document logs, 12 row histories and 16 selection observations\n";
}

if (realpath($argv[0]) === __FILE__) {
    testPickerEvidence();
}
