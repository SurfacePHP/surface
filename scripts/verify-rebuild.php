<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-kit.php';

function kitInputNames(string $target): array
{
    ensure(isset(RC_TARGETS[$target]), 'Unknown kit target');
    return [RC_TARGETS[$target], 'rc-catalog',
        ...($target === 'linux-x64' ? ['rc-installed-desktop', 'rc-installed-android'] : [])];
}

function verifiedKit(object $source, string $target, int $run, string $root, string $output, array $pins): array
{
    $test = $source->branch === 'ci/v1-integration';
    $verify = $test ? integrationVerifyArtifact(...) : rcVerifyArtifact(...);
    [$roots, $origins] = rcKitReceipts($root, $source, $run, $pins, kitInputNames($target), $verify);
    [$entries, $result] = $test
        ? integrationPrepareKit(ROOT, $source, $target, $run, $roots)
        : rcPrepareKit(ROOT, $source, $target, $run, $roots);
    $result['origins'] = $origins;
    if ($target === 'linux-x64') {
        $result['android'] = rcInstalledReport('android', $source->sha, $roots['linux-sdk'], $roots['rc-installed-android']);
    }
    $result['archive'] = $test
        ? integrationKitArchive($output, $source->sha, $target, $entries, $result['files'])
        : rcKitArchive($output, rcIdentity($source->version, $target), $entries, $result['files']);
    ensure($result['archive']['checksums'] === hash('sha256', rcKitSums($result['files'])), 'Different kit checksums');
    echo "$target: SDK $result[sdk], kit {$result['archive']['sha256']}\n";
    return $result;
}

function rebuildReceipt(string $name, object $origin, string $reports, string $cache, string $work): string
{
    $path = "$reports/$name-receipt.json";
    ensure(rcHash($origin->receipt) && is_file($path) && !is_link($path) && filesize($path) <= (16 << 20)
        && hash_file('sha256', $path) === $origin->receipt, "Changed receipt: $name");
    $receipt = readJson($path);
    $item = $receipt->artifact;
    ensure($item == $origin->artifact && $receipt->job == $origin->job && $item->name === $name
        && preg_match('/^sha256:([a-f0-9]{64})$/D', $item->digest, $digest)
        && is_int($item->size_in_bytes) && $item->size_in_bytes > 0 && $item->size_in_bytes <= RC_LIMIT, 'Unexpected origin');
    $file = "$cache/$digest[1].zip";
    ensure(is_file($file) && !is_link($file) && filesize($file) === $item->size_in_bytes
        && (new RcStream())->digest($file) === $digest[1], "Wrong original ZIP: $name");
    $dir = "$work/$name";
    ensure(mkdir($dir, 0700) && copy($path, "$dir/receipt.json"), 'Cannot stage offline receipt');
    rcUnpack($file, "$dir/data", RC_JOBS[$name][2], new RcStream(1));
    return $origin->receipt;
}

function rebuildVerifiedKit(string $report, string $pin, string $cache, string $destination): void
{
    ensure(rcHash($pin) && is_file($report) && !is_link($report) && filesize($report) <= (32 << 20)
        && hash_file('sha256', $report) === $pin, 'Supply the independently recorded report digest');
    $original = readJson($report);
    $suite = $original->suite;
    $inputs = kitInputNames($suite);
    $source = verifiedBuildSource(ROOT, $original->source->sha, $original->source->branch === 'ci/v1-integration');
    $run = $original->result->run;
    $origins = (array) $original->result->origins;
    ensure($source == $original->source && $source == $original->result->source && $original->result->target === $suite
        && is_int($run) && $run > 0 && count($origins) === count($inputs) && !array_diff($inputs, array_keys($origins)),
        'Different checkout, target or inputs');
    ensure(is_dir($cache) && !is_link($cache) && !file_exists($destination) && !is_link($destination), 'Use a fresh destination');
    directory(dirname($destination));
    $work = temporary(dirname($destination), '.rebuild-');
    try {
        foreach ($inputs as $name) {
            $pins[$name] = rebuildReceipt($name, $origins[$name], dirname($report), $cache, $work);
        }
        $output = "$work/output";
        $result = verifiedKit($source, $suite, $run, $work, $output, $pins);
        $bytes = testReportJson(compact('source', 'suite', 'result'));
        ensure(hash('sha256', $bytes) === $pin && $bytes === file_get_contents($report), 'Rebuilt report or archive changed');
        $sums = rcKitSums($result['files']);
        ensure(file_put_contents("$output/$suite.json", $bytes) === strlen($bytes)
            && file_put_contents("$output/SHA256SUMS", $sums) === strlen($sums)
            && !file_exists($destination) && !is_link($destination) && rename($output, $destination), 'Cannot save offline replay');
        echo "PASS replay $suite: $pin, identical archive, checksums and report\n";
    } finally {
        removeTree($work);
    }
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure($argc === 5 && PHP_OS_FAMILY === 'Linux'
        && preg_match_all('/^\s*([^:\s]+):/m', file_get_contents('/proc/self/net/dev'), $devices) === 1 && $devices[1] === ['lo']
        && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN'), 'Use an isolated offline namespace without credentials');
    rebuildVerifiedKit(...array_slice($argv, 1));
}
