<?php

declare(strict_types=1);

require __DIR__ . '/../scripts/build.php';

$source = file_get_contents($argv[1] === '-' ? 'php://stdin' : $argv[1] . '/src/Release.php');
$work = temporary(sys_get_temp_dir(), 'studio-checkout-');
try {
    $git = static fn(string ...$args) => output(
        ['git', '-c', 'core.autocrlf=true', ...$args],
        $work,
        array_replace(getenv(), [
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null',
        ]),
    );
    $git('init', '-q');
    directory("$work/scripts");
    if (is_file(ROOT . '/.gitattributes')) {
        copy(ROOT . '/.gitattributes', "$work/.gitattributes");
    }
    $file = 'scripts/studio-catalog.php';
    $build = 'scripts/studio-build.php';
    copy(ROOT . "/$build", "$work/$build");
    copy(ROOT . "/$file", "$work/$file");
    file_put_contents("$work/sample.txt", "first\nsecond\n");
    $git('add', '--', '.');
    unlink("$work/$file");
    unlink("$work/$build");
    unlink("$work/sample.txt");
    $git('checkout-index', '--', $file, $build, 'sample.txt');
    ensure(!str_contains(file_get_contents("$work/$build"), "\r"), 'Studio Android overlay requires LF');
    if ($argv[1] !== '-') {
        require "$work/$build";
        $entry = 'templates/surface-build.yml';
        $template = file_get_contents("$argv[1]/$entry");
        $lf = str_replace("\r\n", "\n", $template);
        ensure(studioBuildSource($entry, str_replace("\n", "\r\n", $lf)) === $lf, 'Repeated Studio overlay');
    }
    ensure(file_get_contents("$work/sample.txt") === "first\r\nsecond\r\n", 'Missing Windows line endings');
    require "$work/$file";
    ensure(hash('sha256', $source) === STUDIO_BASE_WORKER, 'Unexpected Studio revision');
    $worker = studioCatalogWorker($source);
    ensure(
        hash('sha256', $worker) === STUDIO_CATALOG_WORKER
        && studioCatalogWorker(str_replace("\n", "\r\n", $source)) === $worker
        && studioCatalogWorker($worker) === $worker,
        'Invalid Studio transformation',
    );
    echo
        STUDIO_CATALOG_WORKER,
        "\nVerified Studio transformation with core.autocrlf=true and both source line endings\n";
} finally {
    // Git for Windows marks loose objects read-only, preventing unlink during cleanup.
    $objects = "$work/.git/objects";
    if (PHP_OS_FAMILY === 'Windows' && is_dir($objects)) {
        foreach (filesIn($objects) as $object) {
            chmod($object, 0600);
        }
    }
    removeTree($work);
}
