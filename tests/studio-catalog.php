<?php

declare(strict_types=1);

use Studio\Release;

require __DIR__ . '/support.php';
require __DIR__ . '/../scripts/studio-catalog.php';

// Supply the pinned worker on stdin to exercise the hosted build from a
// local checkout. Both inputs must produce exactly the same executable code.
$studio = realpath($argv[1] ?? ROOT . '/apps/studio');
ensure($studio && is_file("$studio/vendor/autoload.php"), 'Build Studio first');
$source = file_get_contents(($argv[2] ?? '') === '-' ? 'php://stdin' : "$studio/src/Release.php");
$worker = studioCatalogWorker($source);
ensure(studioCatalogWorker($worker) === $worker, 'Studio integration applied twice');
ensure(studioCatalogWorker(str_replace("\n", "\r\n", $source)) === $worker, 'Unexpected Windows source');
ensure(studioCatalogWorker(str_replace("\n", "\r\n", $worker)) === $worker, 'Unexpected Windows worker');
foreach ([$source . ' ', '', str_replace('plugin-add', 'plugin-install', $worker)] as $bad) {
    try {
        studioCatalogWorker($bad);
        throw new LogicException('Unknown Studio worker accepted');
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), 'Unexpected Studio'), 'Unexpected rejection');
    }
}
$dir = workspace('studio-catalog');
$sdk = "$dir/SDK";
$project = "$dir/Project Ω";
directory($sdk);
directory($project);
file_put_contents("$dir/Release.php", $worker);
require "$studio/vendor/autoload.php";
require "$dir/Release.php";
putenv("SURFACE_STUDIO_DATA=$dir");
putenv("SURFACE_STUDIO_SDK=$sdk");
putenv('SURFACE_PLUGIN_CATALOG');
putenv("PATH=$dir");
file_put_contents("$dir/composer", "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> composer.log\n");
chmod("$dir/composer", 0755);
file_put_contents("$sdk/local-plugins.php", <<<'PHP'
    <?php
    file_put_contents('calls.jsonl', json_encode(array_slice($argv, 1))."\n", FILE_APPEND);
    exit($argv[2] === 'surfacephp/missing' ? 1 : 0);
    PHP);
$run = static function (string $task, string $package = 'surfacephp/device') use ($project): void {
    new Release(['task' => $task, 'argument' => $package, 'path' => $project, 'config' => []])->run();
};
touch("$sdk/catalog.sha256");
try {
    $run('plugin-add', 'surfacephp/missing');
    throw new LogicException('Failed catalog command was ignored');
} catch (RuntimeException $error) {
    ensure(str_contains($error->getMessage(), 'exited with code 1'), 'Unexpected worker failure');
}
$run('plugin-add');
$run('plugin-remove');
unlink("$sdk/catalog.sha256");
putenv("SURFACE_PLUGIN_CATALOG=$dir/catalog");
$run('plugin-add');
ensure(!file_exists("$project/composer.log"), 'Offline job called system Composer');
$calls = array_map(static fn($line) => json_decode($line, true), file("$project/calls.jsonl"));
ensure(
    $calls === [
        ['add',    'surfacephp/missing'],
        ['add',    'surfacephp/device'],
        ['remove', 'surfacephp/device'],
        ['add',    'surfacephp/device'],
    ],
    'Unexpected Studio catalog calls',
);
putenv('SURFACE_PLUGIN_CATALOG');
$run('plugin-remove');
ensure(
    file("$project/composer.log", FILE_IGNORE_NEW_LINES) === [
        'remove',
        '--no-interaction',
        '--no-scripts',
        '--no-plugins',
        'surfacephp/device',
    ],
    'Wrong Composer fallback',
);
ensure(glob("$dir/.work-*") === [], 'Studio left a workspace behind');
echo 'Studio catalog: ', hash('sha256', $source), ' -> ', hash('sha256', $worker), "\n";
echo "Catalog failure, add, remove, additional catalog and Composer fallback passed\n";
