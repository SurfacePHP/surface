<?php

declare(strict_types=1);

require __DIR__ . '/cli.php';

$args = array_slice($argv, 2);
$paths = [];
$release = false;
$installer = false;
while ($args) {
    $arg = array_shift($args);
    if ($arg === '--release' && !$release) {
        $release = true;
    } elseif ($arg === '--installer' && !$installer) {
        $installer = true;
    } elseif ($arg === '--platform' || str_starts_with($arg, '--platform=')) {
        ensure(($arg === '--platform' ? array_shift($args) : substr($arg, 11)) === 'windows', 'Expected windows');
    } else {
        ensure(!str_starts_with($arg, '-') && count($paths) < 2, 'Usage: surface build [project] [output] [--release] [--installer]');
        $paths[] = $arg;
    }
}
$ps = getenv('SystemRoot') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
$cmd = [$ps, '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', __DIR__ . '/surface.ps1', 'build', ...$paths];
if ($release) {
    $cmd[] = '-Release';
}
if ($installer) {
    $cmd[] = '-Installer';
}
run($cmd);
