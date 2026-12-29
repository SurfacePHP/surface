<?php

declare(strict_types=1);

// Run in the unmodified candidate checkout. Only the documentation supplement
// and the list of independently recorded digests come from the verifier.
require_once getcwd() . '/scripts/rc-kit.php';
require_once __DIR__ . '/rc6-guides.php';

const REBUILD_COMMIT = '7068930e4a00845854f5fa986cafa22b4b4514af';
const REBUILD_RUN = 52613453353;

function rebuildInputs(string $target): array
{
    ensure(isset(RC_TARGETS[$target]), 'Invalid replay target');
    $inputs = [RC_TARGETS[$target], 'rc-catalog'];
    if ($target === 'linux-x64') {
        $inputs[] = 'rc-installed-desktop';
        $inputs[] = 'rc-installed-android';
    }
    return $inputs;
}

function rebuildMatch(array $result, object $pin, string $json): void
{
    $archive = $result['archive'];
    ensure($archive['checksums'] === hash('sha256', rcKitSums($result['files']))
        && $archive['checksums'] === $pin->checksums, 'Different kit checksums');
    ensure($archive['sha256'] === $pin->archive, 'Different kit archive');
    ensure(hash('sha256', $json) === $pin->report, 'Different producer report');
}

function rebuildKit(string $target, string $cache, string $parent, array $pins): string
{
    $all = readJson(__DIR__ . '/rc6-deliveries.json');
    $required = rebuildInputs($target);
    ensure(isset($all->$target), 'Original artifact not yet pinned');
    $pin = $all->$target;
    $source = rcPinnedSource(ROOT, REBUILD_COMMIT);
    ensure($source->tree === 'bf83cde4d2605a7099356a594d2c713c250cd914'
        && $source->version === '1.0.0-rc.6' && $source->branch === 'ci/rc/1.0.0-rc.6', 'Different candidate');
    $base = rcIdentity($source->version, $target);
    $dest = "$parent/$base";
    ensure(realpath($parent) === $parent && realpath($cache) === $cache && is_dir($parent) && is_dir($cache)
        && !file_exists($dest) && !is_link($dest), 'Use canonical paths and a new destination');
    $run = REBUILD_RUN;
    [$roots, $origins] = rcKitReceipts($cache, $source, $run, $pins, $required);
    [$entries, $result] = rcPrepareKit(ROOT, $source, $target, $run, $roots);
    rcCompleteGuides($entries, $result, ROOT, $source);
    // The hosted report stores Android observations separately from the
    // desktop input receipts. Validate both and preserve that serialization.
    unset($origins['rc-installed-android']);
    $result['origins'] = $origins;
    if ($target === 'linux-x64') {
        $result['android'] = rcInstalledReport('android', REBUILD_COMMIT, $roots['linux-sdk'], $roots['rc-installed-android']);
    }
    $stage = temporary($parent, '.rebuild-');
    try {
        $result['archive'] = rcKitArchive($stage, $base, $entries, $result['files']);
        $suite = $target;
        $report = testReportJson(compact('source', 'suite', 'result'));
        rebuildMatch($result, $pin, $report);
        ensure(file_put_contents("$stage/$target.json", $report) === strlen($report), 'Incomplete kit report');
        $sums = "$pin->archive  $base.zip\n$pin->report  $target.json\n";
        ensure(file_put_contents("$stage/SHA256SUMS", $sums) === strlen($sums), 'Incomplete checksum file');
        ensure(!file_exists($dest) && !is_link($dest) && rename($stage, $dest), 'Output already occupied');
        return $dest;
    } finally {
        if (is_dir($stage)) {
            removeTree($stage);
        }
    }
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure($argc >= 6, 'Use TARGET CACHE OUTPUT NAME=RECEIPT_SHA256 ...');
    [, $target, $cache, $parent] = $argv;
    $pins = [];
    foreach (array_slice($argv, 4) as $arg) {
        ensure(preg_match('/^([a-z-]+)=([a-f0-9]{64})$/D', $arg, $m) === 1 && !isset($pins[$m[1]]), 'Invalid receipt');
        $pins[$m[1]] = $m[2];
    }
    $dir = rebuildKit($target, $cache, $parent, $pins);
    echo "Reproduced original archive and report: $dir\n";
}
