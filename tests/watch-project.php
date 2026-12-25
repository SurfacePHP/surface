<?php

declare(strict_types=1);

// Use the real SDK scripts in a disposable directory, with and without inotify.
require __DIR__ . '/support.php';
$project = workspace('watch');
$stage = workspace('watch-tools');
copy(ROOT . '/scripts/watch-project.php', "$stage/watch-project.php");
file_put_contents("$stage/cli.php", "<?php require_once ROOT . '/scripts/cli.php';\n");
if (PHP_OS_FAMILY === 'Linux') {
    run([
        'cc',
        '-std=c11',
        '-Wall',
        '-Wextra',
        '-Werror',
        '-Os',
        ROOT . '/platform/linux/watch.c',
        '-o',
        "$stage/surface-watch",
    ]);
}
require "$stage/watch-project.php";

function rescan(ProjectWatch $watch): array
{
    until(fn() => $watch->due(false), 'File change notification', 2, 10_000);
    return $watch->snapshot();
}

function testWatch(string $root, bool $native): void
{
    putenv('SURFACE_WATCH_POLL=' . ($native ? '0' : '1'));
    $app = "$root/Мои проекты/app";
    directory($app);
    directory("$app/vendor");
    directory("$app/empty");
    $file = "$app/app.php";
    file_put_contents($file, 'initial');
    $watch = new ProjectWatch($app);
    try {
        $first = $watch->snapshot();
        ensure(count($first) === 1 && !$watch->due(false), 'Unexpected initial scan');
        if ($native) {
            ensure(!$watch->due(true), 'No active inotify subscription');
        }
        file_put_contents("$app/vendor/skip.php", 'ignore');
        foreach (WATCH_IGNORED_SUFFIXES as $suffix) {
            $noise = "$app/debug$suffix";
            file_put_contents($noise, 'log');
            file_put_contents($noise, 'updated');
            unlink($noise);
        }
        if ($native) {
            ensure(!$watch->due(true), 'Watching excluded directory or log writes');
        }
        mkdir("$app/sub.tmp");
        file_put_contents("$app/sub.tmp/item.php", 'source');
        ensure(isset(rescan($watch)["$app/sub.tmp/item.php"]), 'Excluded a source directory by file suffix');
        unlink("$app/sub.tmp/item.php");
        rmdir("$app/sub.tmp");
        ensure(rescan($watch) == $first, 'Temporary source directory retained');
        $timestamp = filemtime($file);
        file_put_contents($file, 'changed');
        touch($file, $timestamp);
        $second = rescan($watch);
        ensure($second != $first && count($second) === 1, 'Same-size change lost');
        file_put_contents("$file.tmp", 'updated');
        rename("$file.tmp", $file);
        ensure(rescan($watch) != $second, 'Atomic save lost');
        file_put_contents("$app/empty/view.php", 'view');
        ensure(count(rescan($watch)) === 2, 'Missed first file in directory');
        mkdir("$app/new");
        file_put_contents("$app/new/change.php", 'added');
        $nested = rescan($watch);
        ensure(count($nested) === 3, 'New subtree missed');
        file_put_contents("$app/new/change.php", 'other');
        ensure(rescan($watch) != $nested, 'New subtree not monitored');
        rename("$app/new", "$app/moved");
        ensure(isset(rescan($watch)["$app/moved/change.php"]), 'Directory rename lost');
        rename("$app/moved", "$root/retired");
        mkdir("$app/moved");
        $replaced = rescan($watch);
        ensure(!isset($replaced["$app/moved/change.php"]), 'Directory replacement lost');
        file_put_contents("$app/moved/new.php", 'new');
        ensure(isset(rescan($watch)["$app/moved/new.php"]), 'Replaced directory not rearmed');
        directory("$root/External Source");
        file_put_contents("$app/surface.web.json", '{"source":"../../External Source"}');
        rescan($watch);
        $outside = "$root/External Source/index.php";
        file_put_contents($outside, 'hello');
        ensure(isset(rescan($watch)[$outside]), 'External Web source missed');
        unlink($outside);
        ensure(!isset(rescan($watch)[$outside]), 'Deletion missed');
    } finally {
        $watch->close();
    }
    echo
        $native ? 'inotify' : 'polling',
        " PASS: replace, same-size edit, subtrees, exclusions, external source, deletion\n";
}

testWatch("$project/portable", false);
if (PHP_OS_FAMILY === 'Linux') {
    testWatch("$project/linux", true);
    $app = "$project/failure";
    directory($app);
    file_put_contents("$app/app.php", 'one');
    $watch = new ProjectWatch($app);
    $one = $watch->snapshot();
    $proc = new ReflectionProperty($watch, 'process');
    $helper = $proc->getValue($watch);
    ensure(is_resource($helper), 'Expected a running helper');
    proc_terminate($helper, 9);
    file_put_contents("$app/app.php", 'two');
    ensure(rescan($watch) != $one && is_resource($proc->getValue($watch)), 'Helper restart lost a change');
    $pid = proc_get_status($proc->getValue($watch))['pid'];
    $child = proc_open([PHP_BINARY, '-r', 'sleep(10);'], [STDIN, STDOUT, STDERR], $pipes);
    try {
        $started = hrtime(true);
        $watch->close();
        ensure((hrtime(true) - $started) < 1_000_000_000 && !file_exists("/proc/$pid"), 'Helper leaked on close');
    } finally {
        stopTest($child);
    }
    rename("$stage/surface-watch", "$stage/original");
    foreach (['exit 1', 'exec sleep 10'] as $command) {
        file_put_contents("$stage/surface-watch", "#!/bin/sh\n$command\n");
        chmod("$stage/surface-watch", 0755);
        $watch = new ProjectWatch($app);
        $started = hrtime(true);
        $old = $watch->snapshot();
        ensure((hrtime(true) - $started) < 4_000_000_000 && !$proc->getValue($watch), 'Failure fallback blocked');
        file_put_contents("$app/app.php", $command);
        ensure(rescan($watch) != $old && !$proc->getValue($watch), 'Failed helper should fall back to polling');
        $watch->close();
    }
    echo "inotify PASS: process exit, restart, inherited descriptors, fallback and bounded handshake\n";
}
