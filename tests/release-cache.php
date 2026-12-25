<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
$dir = workspace('cache');
$sdk = "$dir/sdk";
directory($sdk);
file_put_contents("$sdk/sdk-version", "1.0.0-rc.1\n");
directory("$dir/cache/linux");
file_put_contents("$dir/cache/linux/libsurface_plugin_unlisted.so", 'test-only');
putenv("SURFACE_PLUGIN_CACHE=$dir/cache");
$cmd = [PHP_BINARY, ROOT . '/scripts/package-sdk-release.php', $sdk, 'linux-x64', "$dir/release", '--sdk-only'];
$process = proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes);
ensure(proc_close($process) !== 0 && !glob("$dir/release/*"), 'Unlisted binary copied from the build cache');
echo "Rejected a mixed plugin cache before publishing any files\n";
