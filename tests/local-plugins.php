<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
$dir = workspace('local-plugins');
$sdk = realpath($argv[1]);
$project = "$dir/Пример App";
$env = ['HOME' => $dir, 'COMPOSER_HOME' => "$dir/empty", 'COMPOSER_DISABLE_NETWORK' => '1'] + getenv();
ensure(is_file($sdk), 'Pass the Surface CLI executable');
$run = static function (array $args, ?string $cwd = null) use ($sdk, $env): string {
    return output([$sdk, ...$args], $cwd, $env);
};
$reject = static function (string ...$args) use ($sdk, $project, $env): void {
    $process = proc_open([$sdk, 'plugin', ...$args], [STDIN, STDOUT, STDERR], $pipes, $project, $env);
    ensure(proc_close($process) !== 0, 'Expected an error');
};
$run(['new', $project]);
$hadLocal = is_dir("$project/.surface");
$reject('update', '--dry-run');
ensure(
    is_dir("$project/.surface") === $hadLocal && !file_exists("$project/.surface/local.lock"),
    'Dry run created local state',
);
$catalog = $run(['plugin', 'list'], $project);
ensure(substr_count($catalog, 'surfacephp/') >= 34, 'Missing local packages');
$run(['plugin', 'add', 'device', 'surfacephp/clipboard'], $project);
$manifest = "$project/composer.json";
$lock = "$project/composer.lock";
$installed = "$project/vendor/composer/installed.json";
$version = readJson($manifest)->require->{'surfacephp/device'};
ensure(str_contains($catalog, "surfacephp/device $version\n"), 'Unexpected version');
$clipboard = readJson($manifest)->require->{'surfacephp/clipboard'};
ensure(str_contains($catalog, "surfacephp/clipboard $clipboard\n"), 'Unexpected clipboard version');
ensure(
    array_column(readJson($installed)->packages, 'version', 'name') == [
        'surfacephp/device' => $version,
        'surfacephp/clipboard' => $clipboard,
    ],
    'Missing installed package',
);
ensure(!str_contains(file_get_contents($lock), $dir), 'Checkout-specific dependency');
$before = array_map(static fn($path) => hash_file('sha256', $path), [$manifest, $lock, $installed]);
ensure(str_contains($run(['plugin', 'update', '--dry-run'], $project), 'No changes made.'), 'Dry run missing');
$lockFile = "$project/.surface/local.lock";
$busy = fopen($lockFile, 'c');
ensure(flock($busy, LOCK_EX | LOCK_NB), 'Cannot simulate a concurrent install');
$reject('update', '--dry-run');
fclose($busy);
unlink($lockFile);
$run(['plugin', 'update', '--dry-run'], $project);
ensure(!file_exists($lockFile), 'Dry run recreated the lock file');
if (PHP_OS_FAMILY === 'Linux') {
    $target = "$dir/absent";
    symlink($target, $lockFile);
    $reject('sync');
    $reject('update', '--dry-run');
    ensure(!file_exists($target), 'Followed a lock file symlink');
    unlink($lockFile);
}
$reject('update', '--unknown');
$savedManifest = file_get_contents($manifest);
$future = readJson($manifest);
$future->provide->{'surfacephp/surface'} = '999.99.99';
writeJson($manifest, $future);
$reject('update', '--dry-run');
$reject('update');
ensure(readJson($manifest)->provide->{'surfacephp/surface'} === '999.99.99', 'Downgraded the project SDK');
file_put_contents($manifest, $savedManifest);
$custom = readJson($manifest);
$custom->require->{'surfacephp/device'} = '*';
writeJson($manifest, $custom);
$reject('update');
ensure(readJson($manifest)->require->{'surfacephp/device'} === '*', 'Overwrote custom requirement');
file_put_contents($manifest, $savedManifest);
$reject('add', 'does-not-exist');
file_put_contents("$project/vendor/surfacephp/device/changed", 'keep');
$reject('update');
$reject('remove', 'device');
ensure(file_get_contents("$project/vendor/surfacephp/device/changed") === 'keep', 'Lost local changes');
unlink("$project/vendor/surfacephp/device/changed");
$local = "$project/.surface/local";
$saved = file_get_contents($lock);
file_put_contents($lock, $saved . " \n");
$reject('update', '--dry-run');
$reject('sync');
ensure(file_get_contents($lock) === $saved . " \n", 'Lost local composer.lock changes');
file_put_contents($lock, $saved);
file_put_contents("$local/note.txt", 'retain');
$reject('add', 'files');
ensure(file_get_contents("$local/note.txt") === 'retain', 'Overwrote unrelated files');
unlink("$local/note.txt");
$archive = glob("$local/packages/device-*.zip")[0];
$contents = file_get_contents($archive);
file_put_contents($archive, 'changed');
$reject('update');
$reject('remove', 'device');
ensure(file_get_contents($archive) === 'changed', 'Deleted modified artifact');
file_put_contents($archive, $contents);
$state = readJson("$local/state.json");
writeJson("$local/state.json", ['vendor' => $state->vendor]);
$reject('remove', 'device');
$run(['plugin', 'sync'], $project);
ensure(isset(readJson("$local/state.json")->composerLock), 'Did not migrate verified legacy metadata');
ensure(
    $before === array_map(static fn($path) => hash_file('sha256', $path), [$manifest, $lock, $installed]),
    'Failed update changed live files',
);
$run(['plugin', 'remove', 'clipboard'], $project);
ensure(array_column(readJson($installed)->packages, 'name') === ['surfacephp/device'], 'Unexpected installed package');
ensure(!is_dir("$project/vendor/surfacephp/clipboard"), 'Removed plugin still present');
$copy = "$dir/Moved copy";
mkdir($copy);
foreach (['composer.json', 'composer.lock', 'app.php'] as $name) {
    copy("$project/$name", "$copy/$name");
}
$run(['plugin', 'sync'], $copy);
ensure(is_file("$copy/vendor/surfacephp/device/src/Device.php"), 'Could not restore local package');
$run(['plugin', 'update'], $copy);
ensure(
    readJson("$copy/composer.json")->require->{'surfacephp/device'} === $version,
    'Unexpected change to current pin',
);
$run(['plugin', 'remove', 'device'], $project);
ensure(readJson($installed)->packages === [], 'Expected empty project');
echo "Offline catalog, Composer versions, edit protection, state migration, removal and recovery passed\n";
