<?php

declare(strict_types=1);

require_once __DIR__ . '/rc6-rebuild.php';

// Restore one original Actions ZIP using a separately authenticated receipt.
// No network, credential, shell command from the index or artifact PHP is needed.
function cacheRebuildInput(string $index, string $pin, string $name, string $zip, string $cache): string
{
    ensure(rcHash($pin) && is_file($index) && !is_link($index) && filesize($index) < 1048576
        && hash_file('sha256', $index) === $pin, 'Different rebuild index');
    $record = readJson($index);
    $source = rcPinnedSource(ROOT, REBUILD_COMMIT);
    $supported = array_unique(array_merge(...array_map(rebuildInputs(...), array_keys(RC_TARGETS))));
    ensure($record->source == $source && $record->suite === 'rebuild-index'
        && in_array($name, $supported, true) && isset($record->result->inputs->$name), 'Wrong rebuild input');
    $input = $record->result->inputs->$name;
    $receipt = dirname($index) . "/$name-receipt.json";
    ensure(is_file($receipt) && !is_link($receipt) && filesize($receipt) < 1048576
        && hash_file('sha256', $receipt) === $input->receipt, 'Different recorded receipt');
    $artifact = readJson($receipt)->artifact;
    ensure($artifact->id === $input->id && $artifact->name === $name && $artifact->digest === "sha256:$input->sha256"
        && $artifact->size_in_bytes === $input->bytes && $input->bytes > 0 && $input->bytes <= RC_LIMIT
        && is_file($zip) && !is_link($zip) && filesize($zip) === $input->bytes
        && (new RcStream())->digest($zip) === $input->sha256, 'Different original Actions ZIP');
    $dest = "$cache/$name";
    ensure(is_dir($cache) && realpath($cache) === $cache && !file_exists($dest) && !is_link($dest), 'Use an empty cache slot');
    $tmp = temporary($cache, '.input-');
    try {
        rcUnpack($zip, "$tmp/data", RC_JOBS[$name][2], new RcStream(1));
        ensure(copy($receipt, "$tmp/receipt.json"), 'Cannot copy receipt');
        $checked = rcVerifyArtifact($tmp, $name, $source->sha, $input->receipt, $source->tree, REBUILD_RUN);
        ensure($checked->version === $source->version && $checked->branch === $source->branch, 'Wrong SDK generation');
        if ($name === 'rc-catalog') {
            rcValidateCatalog("$tmp/data", readJson(ROOT . '/scripts/component-versions.json'));
        }
        ensure(!file_exists($dest) && !is_link($dest) && rename($tmp, $dest), 'Cannot save cache entry');
    } finally {
        if (is_dir($tmp)) {
            removeTree($tmp);
        }
    }
    return "$name=$input->receipt";
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure($argc === 6, 'Supply INDEX SHA256 NAME ACTIONS_ZIP CACHE');
    echo cacheRebuildInput(...array_slice($argv, 1)), "\n";
}
