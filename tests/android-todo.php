<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
androidArgs('dev.surfacephp.app', 'todo-test', '5037');
function todo(string $name, string $pattern): array
{
    return until(
        function () use ($name, $pattern) {
            $rows = cropped($name, .75, .4, true);
            return preg_match("/$pattern/i", textOf($rows)) ? $rows : null;
        },
        $pattern,
        25,
        500000,
    );
}

$pids = [];
$restart = function () use (&$pids) {
    launch();
    array_push($pids, ...explode(' ', deviceShell('pidof', PACKAGE)));
};
try {
    $restart();
    $empty = '0\s+tasks\s+remaining';
    todo('initial', $empty);
    preg_match_all('/-?\d+/', appButton('Add')['bounds'], $matches);
    [$x, $y, , $bottom] = $matches[0];
    tap($x / 2, ($y + $bottom) / 2);
    deviceShell('input', 'text', 'surface%stest');
    todo('typed', 'surface\s+test');
    tapNode(appButton('Add'));
    [$x, $y] = position(todo('added', '1\s+tasks\s+remaining'), 'test');
    tap(max(20, $x - 120), $y);
    todo('completed', $empty);
    $restart();
    $rows = todo('restarted', $empty);
    ensure(position($rows, 'test') !== null, 'Task not restored');
    tapNode(appButton('Delete'));
    todo('deleted', $empty);
    $restart();
    ensure(!position(todo('empty', $empty), 'delete'), 'Deleted task restored');
    ensure(
        !array_filter(
            nodes(),
            fn($n) => $n['package'] === PACKAGE && in_array('Delete', [$n['text'], $n['content-desc']], true),
        ),
        'Delete button still visible',
    );
    echo "Android Todo UI and persistence tests passed\n";
} finally {
    file_put_contents(ARTIFACTS . '/logcat.txt', implode("\n", array_map(fn($pid) => adb(
        'logcat',
        '-d',
        '--pid',
        $pid,
    ), array_unique($pids))));
}
