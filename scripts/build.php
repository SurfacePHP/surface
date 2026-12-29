<?php

declare(strict_types=1);

require_once __DIR__ . '/cli.php';

const ROOT = __DIR__ . '/..';

// The SDK distributes both the mirrored repositories and the in-tree packages.
// Only the former (excluding AdMob) are compiled into the stock Go launcher.
function inTreePlugins(): array
{
    static $packages = null;
    if ($packages !== null) {
        return $packages;
    }
    $pins = [];
    foreach (readJson(ROOT . '/packages/versions.json') as $path => $pin) {
        ensure(preg_match('~^packages/([a-z][a-z0-9-]+)$~D', $path, $match) === 1, "Invalid package path: $path");
        $pins[$match[1]] = $pin;
    }
    ensure(count($pins) === 50, 'Incomplete in-tree package list');
    return $packages = $pins;
}

function publicPluginPath(string $slug): string
{
    ensure(preg_match('/^[a-z][a-z0-9-]+$/D', $slug) === 1, 'Invalid package slug');
    return (isset(inTreePlugins()[$slug]) ? 'packages/' : 'plugins/') . $slug;
}

function stockGoPackages(array $packages): array
{
    return array_diff_key($packages, inTreePlugins(), ['admob' => true, 'dev-client' => true]);
}

function output(array $command, ?string $cwd = null, ?array $env = null): string
{
    ensure(array_is_list($command) && is_string($command[0] ?? null) && $command[0] !== '', 'Missing build tool');
    $process = proc_open($command, [STDIN, ['pipe', 'w'], STDERR], $pipes, $cwd, $env, ['bypass_shell' => true]);
    ensure(is_resource($process), "Cannot launch $command[0]");
    $data = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    ensure(proc_close($process) === 0, "Failed: $command[0]");
    return $data;
}

function filesIn(string $root): Generator
{
    $dir = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($dir) as $file) {
        ensure(!$file->isLink() && $file->isFile(), "Unsupported file: $file");
        yield str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1)) => $file->getPathname();
    }
}

function sdkVersion(): string
{
    $metadata = json_decode(output([
        'cargo',
        'metadata',
        '--no-deps',
        '--format-version',
        '1',
    ], ROOT), flags: JSON_THROW_ON_ERROR);
    foreach ($metadata->packages as $package) {
        if (realpath($package->manifest_path) === realpath(ROOT . '/Cargo.toml')) {
            return $package->version;
        }
    }
    throw new RuntimeException('Missing root Cargo package');
}

if (realpath($argv[0]) === __FILE__) {
    echo sdkVersion() . "\n";
}
