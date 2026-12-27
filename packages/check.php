<?php

declare(strict_types=1);

require __DIR__ . '/../tests/support.php';
require __DIR__ . '/../scripts/package-catalog.php';

$root = workspace('candidate-catalog');
foreach (['first', 'second'] as $pass) {
    directory("$root/$pass/packages");
    foreach (['battery', 'preferences'] as $slug) {
        $result = catalogPackage("$root/$pass", $slug, __DIR__ . "/$slug", '1.0.0-rc.1', null);
        ensure($pass === 'first' || $hashes[$slug] === $result['sha256'], "Unstable archive: $slug");
        $hashes[$slug] = $result['sha256'];
    }
}
echo json_encode($hashes, JSON_THROW_ON_ERROR), "\n";
