<?php

declare(strict_types=1);

require __DIR__ . '/../../tests/support.php';
require __DIR__ . '/check.php';

$data = workspace('mobile-results');
$rejected = 0;
foreach ([1, 2] as $pass) {
    output([PHP_BINARY, __DIR__ . '/fixture.php', $argv[1]], null, [
        'SURFACE_AUTOLOAD' => ROOT . '/autoload.php',
        'SURFACE_DATA_DIR' => $data,
        'PROBE_PHASE' => (string) $pass,
    ] + getenv());
    $row = readJson("$data/probe-$pass.json");
    verifyMobile($row, 'android', $pass);
    ensure($pass === 1 || $row->opened === true, 'Wrong URL');
    $ios = clone $row;
    $ios->info = clone $row->info;
    $ios->info->version = '1.0';
    $ios->info->build = 1;
    $ios->battery = 'unavailable';
    verifyMobile($ios, 'ios', $pass);
    $invalid = ['pass' => 0, 'battery' => 'unavailable', 'info' => null, 'directory' => null,
        'storage' => 'stale', 'qr' => 'wrong', 'error' => 'failed'];
    if ($pass === 2) {
        $invalid += ['opened' => false, 'urlError' => 'denied'];
    }
    foreach ($invalid + ['id' => 'stale', 'name' => '', 'version' => '1.0', 'build' => '71', 'development' => 1]
        as $key => $value) {
        $bad = clone $row;
        if (array_key_exists($key, $invalid)) {
            $bad->$key = $value;
        } else {
            $bad->info = clone $row->info;
            $bad->info->$key = $value;
        }
        try {
            verifyMobile($bad, 'android', $pass);
        } catch (RuntimeException) {
            ++$rejected;
            continue;
        }
        throw new RuntimeException("Accepted modified $key");
    }
}
ensure($rejected === 26, 'Missing negative fixture');
echo "Mobile fixture: two PHP processes, simulated callbacks, $rejected rejected reports\n";
