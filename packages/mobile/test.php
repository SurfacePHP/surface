<?php

declare(strict_types=1);

require __DIR__ . '/../../tests/support.php';
require __DIR__ . '/check.php';

$data = workspace('mobile-results');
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
    $ios->battery = 'unavailable';
    verifyMobile($ios, 'ios', $pass);
    foreach (['pass' => 0, 'battery' => 'unavailable', 'info' => (object) ['development' => 1],
        'storage' => 'stale', 'qr' => 'wrong', 'error' => 'failed'] as $key => $value) {
        $bad = clone $row;
        $bad->$key = $value;
        try {
            verifyMobile($bad, 'android', $pass);
        } catch (RuntimeException) {
            continue;
        }
        throw new RuntimeException("Accepted modified $key");
    }
}
echo "Mobile fixture: two PHP processes, simulated callbacks, 12 rejected reports\n";
