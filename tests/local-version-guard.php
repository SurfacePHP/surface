<?php

declare(strict_types=1);

// An older CLI must not rewrite newer projects during ordinary package work.
require __DIR__ . '/support.php';
$sdk = realpath($argv[1]);
$home = workspace('version-guard');
$env = ['HOME' => $home, 'COMPOSER_HOME' => "$home/composer", 'COMPOSER_DISABLE_NETWORK' => '1'] + getenv();
$start = "$home/base";
output([$sdk, 'new', $start], env: $env);
output([$sdk, 'plugin', 'add', 'device', 'clipboard'], $start, $env);
$snapshot = static function (string $path): array {
    $hashes = [];
    foreach (filesIn($path) as $name => $file) {
        $hashes[$name] = hash_file('sha256', $file);
    }
    ksort($hashes);
    return $hashes;
};
$failed = [];
$cases = [
    ['sdk',     'sync'],
    ['sdk',     'remove', 'clipboard'],
    ['sdk',     'add',    'files'],
    ['sdk',     'update'],
    ['sdk',     'update', '--dry-run'],
    ['package', 'add',    'device'],
    ['package', 'add',    'surfacephp/device'],
    ['lock',    'sync'],
    ['lock',    'add',    'device'],
    ['lock',    'remove', 'clipboard'],
];
foreach ($cases as $index => $case) {
    $type = array_shift($case);
    $directory = "$home/Project $index Ω";
    copyTree($start, $directory);
    $file = "$directory/composer.json";
    $manifest = readJson($file);
    if ($type === 'sdk') {
        $manifest->provide->{'surfacephp/surface'} = '999.99.99';
    } elseif ($type === 'package') {
        $manifest->require->{'surfacephp/device'} = '999.99.99';
    } else {
        // A project restored from sources may only have the manifest and lock.
        removeTree("$directory/vendor");
        removeTree("$directory/.surface");
        $lock = readJson("$directory/composer.lock");
        foreach ($lock->packages as $package) {
            if ($package->name === 'surfacephp/device') {
                $package->version = '999.99.99';
            }
        }
        writeJson("$directory/composer.lock", $lock);
    }
    writeJson($file, $manifest);
    if ($type === 'lock') {
        directory("$directory/.surface");
        touch("$directory/.surface/local.lock");
    }
    $before = $snapshot($directory);
    $process = proc_open([$sdk, 'plugin', ...$case], [STDIN, ['pipe', 'w'], ['redirect', 1]], $pipes, $directory, $env);
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $result = proc_close($process);
    $name = "$type: " . implode(' ', $case);
    if ($result === 0 || !str_contains($text, 'downgrade') || $snapshot($directory) !== $before) {
        echo "FAIL $name (exit $result)\n";
        $failed[] = $name;
    } else {
        echo "PASS $name\n";
    }
}
ensure(!$failed, 'Newer SDK or package pins were not protected: ' . implode(', ', $failed));
