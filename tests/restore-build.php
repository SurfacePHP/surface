<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/verify-build.php';

// Run the entire source export before starting the platform builds. The
// independent observer repeats it against the original hosted catalog ZIP.
function testSourceRestore(string $sha, string $branch, string $catalog, string $studio): void
{
    require_once ROOT . '/scripts/verify-sources.php';
    $source = verifiedBuildSource(ROOT, $sha, $branch === 'ci/v1-integration');
    ensure($source->branch === $branch, 'Wrong source branch');
    $pin = hash_file('sha256', "$catalog/catalog/catalog.json");
    $root = temporary(sys_get_temp_dir(), 'restore-');
    try {
        $proof = restoreProof($source, $root, $catalog, $pin, $studio);
        ensure(
            $proof['catalog'] === $pin
            && $proof['components'] === 89
            && rcHash($proof['manifest'])
            && rcHash($proof['checksums']),
            'Missing source restoration proof',
        );
        echo 'Rebuilt source manifest: ', $proof['manifest'], "\n";
        echo 'Rebuilt source checksums: ', $proof['checksums'], "\n";
    } finally {
        removeTree($root);
    }
}

umask(0077);
ensure($argc === 5, 'Expected commit, branch, catalog parent and Studio checkout');
testSourceRestore(...array_slice($argv, 1));
