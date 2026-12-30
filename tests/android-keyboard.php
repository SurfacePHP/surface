<?php

declare(strict_types=1);

// Android 15 reports the editor on both sides of the input connection.
// During a hand-off the app can already name the new editor while the IME
// still names its predecessor. Keep only numeric IDs from our own fixture.
function keyboardConnections(string $state): array
{
    preg_match_all('/^\h*packageName=dev\.surfacephp\.features autofillId=(\d+)\h+fieldId=-?\d+\h/m', $state, $matches);
    return array_map(intval(...), $matches[1]);
}

function nextKeyboardConnection(array $connections, array $used): ?int
{
    if (count($connections) < 3 || count(array_unique($connections)) !== 1) {
        return null;
    }
    $id = $connections[0];
    return $id > 0 && !in_array($id, $used, true) ? $id : null;
}

if (realpath($argv[0]) === __FILE__) {
    require_once __DIR__ . '/support.php';
    $first = 1073741825;
    $second = 1073741824;
    $third = 1073741826;
    $dump = static fn(int ...$ids) => implode("\r\n", array_map(
        static fn($id) => "    packageName=dev.surfacephp.features autofillId=$id fieldId=-1 fieldName=null",
        $ids,
    ));
    $used = [];
    foreach ([$first, $second, $third] as $id) {
        $state = $dump($id, $id, $id);
        $connections = keyboardConnections($state);
        ensure(nextKeyboardConnection($connections, $used) === $id, 'Missing new input');
        $used[] = $id;
        ensure(nextKeyboardConnection($connections, $used) === null, 'Reused input');
    }
    foreach ([
        '',
        $dump(0, 0, 0),
        $dump($first, 0, 0),
        $dump($second, $first, $first),
        $dump($second, $second, $first),
        $dump($first, $first),
        str_replace('.features ', '.features.other ', $dump($first, $first, $first)),
    ] as $state) {
        ensure(nextKeyboardConnection(keyboardConnections($state), []) === null, 'Accepted a stale or partial input');
    }
    echo "PASS: three distinct editor connections, ten stale, mixed or missing states rejected\n";
}
