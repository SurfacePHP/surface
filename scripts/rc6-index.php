<?php

declare(strict_types=1);

require_once __DIR__ . '/rc6-cache.php';

const REPLAY_OUTPUTS = [
    'linux-x64' => [52630920335, 162868801427, 18192539441,
        '9057d249bdc9ffa8840a3201f43cc0b514b2e17f6cc07ff20d7c0f94b5f97fb4',
        'a9524c3787b6dd4accb660ddc211eaabeb9f133db3b4fc4958a9ccfc895075bf'],
    'windows-x64' => [52630695762, 162868025797, 18192380527,
        '82c05539f737a6885d3a3edb2ae0d4854b7fbda7f7e5dcd83088d7d3d55f5ac8',
        '9c1200c6de41d8a930fb8d787601e71787c5f87610928b26491504eff1175518'],
    'macos-arm64' => [52630695762, 162868026611, 18192355342,
        '73a12650cdc22d1c54b12158de1919bfa001b1892a4eb62965257b45121f60ba',
        'f3b878fd97dc5992c76a056a46aacc8ea7501d431948780dba618d97c0afb0ef'],
];

function rebuildIndex(object $source, string $root): array
{
    $pins = readJson(__DIR__ . '/rc6-deliveries.json');
    $inputs = $targets = [];
    $catalog = null;
    foreach (REPLAY_OUTPUTS as $target => [$id, $jobId, $artifact, $hash, $report]) {
        [$sha, $tree] = $id === 52630920335
            ? ['fc3c71a163ca70b89ac733c70d7bd97460226b3a', '6aa682bfabeee41bfa1f61c36c758396fb039693']
            : ['ca72f2a3cb7ef2e58e4f3bc0ad7a6b3dd76fb2d1', 'ae3b7e85d8eb76f2d5381979e7d92357b5e76270'];
        $branch = 'ci/verify-rc6';
        $suite = "replay-$target";
        [, $job, $artifacts] = originalJob((object) compact('sha', 'tree', 'branch'), $id, "verify ($suite)", 'ubuntu-24.04',
            ['Check both source trees before reading artifacts', 'Validate original producer, SHA-256, inventory and observations',
                'Rebuild the original kit and report without network access']);
        $item = rcOne($artifacts, "verified-$suite-" . COMMIT);
        ensure($job->id === $jobId && $job->run_attempt === 1 && $item->id === $artifact && !$item->expired
            && $item->digest === "sha256:$hash" && $item->size_in_bytes > 0 && $item->size_in_bytes < 1048576
            && $item->workflow_run->id === $id && $item->workflow_run->head_sha === $sha
            && $item->workflow_run->head_repository_id === RC_REPO_ID && $item->workflow_run->repository_id === RC_REPO_ID,
            'Wrong offline rebuild job');
        $proof = (object) ['run' => $id, 'job' => $job, 'artifact' => $item];
        $log = rcApi("jobs/$jobId/logs");
        $logHash = rcVerifyUpload($proof, $log);
        $dir = downloadVerified($proof, "$root/$suite");
        $delivery = $pins->$target;
        $base = rcIdentity($source->version, $target);
        $sums = "$delivery->archive  $base.zip\n$delivery->report  $target.json\n";
        $expected = ["$target.sha256" => hash('sha256', $sums), "$target.json" => $delivery->report, "$suite.json" => $report];
        $plan = readJson("$dir/$suite.json");
        $kit = readJson("$dir/$target.json");
        $result = $kit->result;
        ensure($plan->source == $source && $plan->suite === $suite && $plan->result->target === $target
            && $kit->source == $source && $kit->suite === $target && $result->source == $source
            && $result->run === PRODUCER && $result->target === $target && $result->catalog === GENERATION
            && $result->archive->name === "$base.zip" && $result->archive->sha256 === $delivery->archive
            && $result->archive->checksums === $delivery->checksums && $result->archive->files === count((array) $result->files) + 1
            && hash('sha256', rcKitSums((array) $result->files)) === $delivery->checksums, 'Different kit report');
        $packages = array_filter((array) $result->files, fn($key) => str_starts_with($key, 'catalog/'), ARRAY_FILTER_USE_KEY);
        $catalog ??= $packages;
        ensure($catalog === $packages && count($packages) === 86 && $packages['catalog/catalog.json'] === GENERATION,
            'Different Composer archives across kits');
        $required = rebuildInputs($target);
        ensure(array_keys((array) $plan->result->pins) === $required, 'Different replay plan');
        foreach ($required as $name) {
            $key = "$name-receipt.json";
            $digest = $expected[$key] = $plan->result->pins->$name;
            $receipt = readJson("$dir/$key");
            $upload = $receipt->artifact;
            ensure($receipt->schema === 2 && $receipt->run === PRODUCER && $receipt->sha === COMMIT
                && $receipt->tree === $source->tree && $receipt->job->conclusion === 'success' && $upload->name === $name
                && ($name === 'rc-installed-android' || $result->origins->$name->receipt === $digest), 'Unexpected receipt');
            $entry = ['id' => $upload->id, 'bytes' => $upload->size_in_bytes, 'sha256' => substr($upload->digest, 7),
                'receipt' => $digest, 'job' => $receipt->job->id];
            if (isset($inputs[$name])) {
                ensure($inputs[$name] === $entry, 'Inconsistent shared input');
            } else {
                $inputs[$name] = $entry;
                ensure(copy("$dir/$key", "$root/verified/$key"), 'Cannot save rebuild receipt');
            }
        }
        ksort($expected, SORT_STRING);
        ensure((array) $proof->files === $expected, 'Unexpected replay files');
        foreach (["PASS $suite $report", "$base.zip: OK", "$target.json: OK", ...explode("\n", trim($sums))] as $line) {
            ensure(substr_count(str_replace("\r\n", "\n", $log), " $line\n") === 1, "Missing replay confirmation: $line");
        }
        $targets[$target] = compact('id', 'jobId', 'artifact', 'hash', 'logHash', 'required', 'delivery');
        echo "Verified $target: $report, $delivery->archive\n";
    }
    ksort($inputs);
    ensure(count($inputs) === 6 && count($targets) === 3, 'Missing rebuild inputs');
    foreach ($inputs as $name => $input) {
        echo "$name: $input[id] $input[sha256] $input[receipt]\n";
    }
    return compact('targets', 'inputs', 'catalog');
}
