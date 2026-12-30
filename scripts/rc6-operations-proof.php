<?php

declare(strict_types=1);

require_once __DIR__ . '/rc6-host-proof.php';
require_once __DIR__ . '/rc6-operations.php';

// Recompute the package inventory from the release ZIPs. Do not load PHP or
// trust lists of installed files supplied by the desktop application.
function operationsInventory(string $catalog): array
{
    $budget = new RcStream();
    ensure($budget->digest("$catalog/catalog.json") === OPS_CATALOG && count(OPS_PACKAGES) === 16,
        'Unexpected desktop catalog');
    $entries = readJson("$catalog/catalog.json")->packages;
    $versions = readJson(ROOT . '/scripts/component-versions.json')->plugins;
    $result = [];
    foreach (OPS_PACKAGES as $slug) {
        $item = $entries->{"surfacephp/$slug"};
        $path = "$catalog/packages/$slug-$item->version.zip";
        ensure($versions->$slug === $item->version && $budget->digest($path) === $item->sha256,
            "Different package: $slug");
        $zip = apkFile($path);
        $installed = $api = 0;
        try {
            foreach (rcZipMembers($zip, true) as $file => [$index]) {
                rcZipDigest($zip, $index, $budget);
                ++$installed;
                if (str_starts_with($file, 'src/') && str_ends_with($file, '.php')) {
                    ++$api;
                }
            }
        } finally {
            $zip->close();
        }
        ensure($api > 0, "No PHP API: $slug");
        $result[$slug] = ['version' => $item->version, 'zip' => $item->sha256, 'installed' => $installed, 'api' => $api];
    }
    return $result;
}

function operationsObservations(string $target, object $input, object $report, array $inventory): array
{
    $pin = hostKit($target, $input);
    $windows = $target === 'windows-x64';
    ensure($report->target === $target && rcHash($report->binary)
        && in_array($report->fixture, rcSourceHashes(__DIR__ . '/rc6-operations-app.php', $windows), true)
        && in_array($report->validator, rcSourceHashes(__DIR__ . '/rc6-operations.php', $windows), true)
        && array_keys((array) $report->packages) === OPS_PACKAGES && array_keys($inventory) === OPS_PACKAGES,
        'Incomplete desktop export or different fixture');
    foreach ($inventory as $slug => $item) {
        $entry = $report->packages->$slug;
        ensure($entry->version === $item['version'] && $entry->zip === $item['zip'] && $entry->installed === $item['installed']
            && is_int($entry->exported) && $entry->exported >= $item['api'] && $entry->exported <= $item['installed'],
            "Unexpected $target package: $slug");
    }
    ensure(is_array($report->launches) && array_keys($report->launches) === [0, 1], 'Expected two desktop launches');
    $counts = $markers = [];
    foreach ($report->launches as $index => $launch) {
        $pass = $index + 1;
        ensure($launch->pass === $pass && $launch->exit === 0 && is_array($launch->events)
            && array_is_list($launch->events) && count($launch->events) === 56 - $index, 'Wrong launch or incomplete observations');
        $markers[] = operationsEvents($target, $pass, $launch->events);
        $order = array_column($launch->events, 0);
        foreach (['editor', 'rich', 'terminal', 'speech', 'photos', 'picker', 'push', 'thread'] as $key) {
            ensure(array_search($key, $order, true) < array_search("done-$key", $order, true), "Premature completion: $key");
        }
        $counts[] = count($order);
    }
    ensure($markers[0] !== $markers[1], 'Clipboard marker reused');
    return ['target' => $target, 'archive' => $pin->archive, 'catalog' => OPS_CATALOG, 'packages' => count($inventory),
        'observations' => $counts, 'backgroundTask' => 391, 'installedBuild' => 42];
}

function rejectOperationsChanges(string $target, object $input, object $report, array $inventory): int
{
    $changes = [
        static fn($i, $r) => $i->archive->sha256 = str_repeat('0', 64),
        static fn($i, $r) => $i->origin->id++,
        static fn($i, $r) => $r->fixture = $r->validator,
        static fn($i, $r) => $r->validator = $r->fixture,
        static fn($i, $r) => $r->target = 'linux-x64',
        static fn($i, $r) => $r->binary = '',
        static fn($i, $r) => $r->packages->device->installed++,
        static fn($i, $r) => $r->packages->editor->exported = 0,
        static fn($i, $r) => $r->packages->camera->version = '0.0.0',
        static fn($i, $r) => array_pop($r->launches),
        static fn($i, $r) => $r->launches[1] = $r->launches[0],
        static fn($i, $r) => $r->launches[1]->exit = 1,
        static fn($i, $r) => array_pop($r->launches[0]->events),
        static fn($i, $r) => $r->launches[0]->events[0] = $r->launches[0]->events[1],
    ];
    foreach (OPS_PACKAGES as $slug) {
        $changes[] = static fn($i, $r) => $r->packages->$slug->zip = str_repeat('0', 64);
    }
    foreach ($report->launches as $index => $launch) {
        foreach ($launch->events as $n => $_) {
            $changes[] = static fn($i, $r) => $r->launches[$index]->events[$n][1] = false;
        }
    }
    $first = array_column($report->launches[0]->events, 2, 0);
    $second = array_column($report->launches[1]->events, 2, 0);
    $positions = array_flip(array_column($report->launches[1]->events, 0));
    foreach (['read' => $first['read'], 'restored' => [], 'due' => [391], 'update-42' => true, 'update-43' => false,
        'bio-2' => !$second['bio-1'], 'camera-2' => !$second['camera-1'], 'access-1' => null] as $key => $bad) {
        $changes[] = static fn($i, $r) => $r->launches[1]->events[$positions[$key]][2] = $bad;
    }
    foreach ([['schedule', 'cancel'], ['written', 'reset'], ['rich', 'done-rich']] as [$a, $b]) {
        $changes[] = static function ($i, $r) use ($positions, $a, $b) {
            $events = &$r->launches[1]->events;
            [$events[$positions[$a]], $events[$positions[$b]]] = [$events[$positions[$b]], $events[$positions[$a]]];
        };
    }
    foreach ($changes as $change) {
        [$i, $r] = json_decode(json_encode([$input, $report], JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $change($i, $r);
        try {
            operationsObservations($target, $i, $r, $inventory);
        } catch (RuntimeException) {
            continue;
        }
        throw new LogicException("Accepted a changed $target desktop report");
    }
    return count($changes);
}

function operationsProof(string $root, string $target, string $catalog, array $producer): array
{
    [$id, $jobId, $artifactId, $digest, $sha, $tree, $reportHash] = $producer;
    $runner = match ($target) {
        'windows-x64' => 'windows-2022',
        'macos-arm64' => 'macos-15',
    };
    $branch = 'ci/verify-rc6';
    $steps = ['Verify the original RC.6 delivery and both ZIP layers', 'Install sixteen plugins and export the application',
        'Exercise the exported PHP APIs in two fresh processes'];
    [$run, $job, $uploads] = originalJob((object) compact('sha', 'tree', 'branch'), $id, "operations ($target)", $runner, $steps);
    $name = "operations-$target-$job->run_attempt";
    $item = rcOne($uploads, $name);
    $origin = $item->workflow_run;
    ensure($job->id === $jobId && $item->id === $artifactId && $item->digest === "sha256:$digest"
        && $origin->id === $id && $origin->head_sha === $sha && $origin->head_branch === $branch
        && $origin->repository_id === RC_REPO_ID && $origin->head_repository_id === RC_REPO_ID
        && !$item->expired && $item->size_in_bytes > 0 && $item->size_in_bytes < 131072, 'Wrong operations upload');
    $proof = (object) ['schema' => 2, 'repository' => RC_REPO, 'repository_id' => RC_REPO_ID,
        'run' => $id, 'workflow' => $run->workflow_id, 'sha' => $sha, 'tree' => $tree, 'branch' => $branch,
        'job' => rcFields($job, ['id', 'name', 'runner_id', 'labels', 'run_attempt', 'started_at', 'completed_at', 'conclusion']),
        'artifact' => rcFields($item, ['id', 'name', 'digest', 'size_in_bytes', 'created_at'])];
    $log = rcApi("jobs/$jobId/logs");
    $proof->job->logSha256 = rcVerifyUpload($proof, $log);
    $dir = downloadVerified($proof, "$root/$name");
    ensure(array_keys((array) $proof->files) === ['input.json', 'operations.json']
        && $proof->files->{'operations.json'} === $reportHash, 'Different desktop report');
    $input = readJson("$dir/input.json");
    $report = readJson("$dir/operations.json");
    $inventory = operationsInventory($catalog);
    $checked = operationsObservations($target, $input, $report, $inventory);
    $lines = [];
    foreach ($report->launches as $launch) {
        foreach ($launch->events as [$step]) {
            $lines[] = "$launch->pass $step PASS";
        }
        $lines[] = "PASS $target launch $launch->pass: " . count($launch->events) . ' observations';
    }
    $lines[] = "PASS operations $reportHash";
    preg_match_all('/^\\d{4}-\\d\\d-\\d\\dT\\S+Z ((?:[12] [a-z0-9-]+ (?:PASS|FAIL)|PASS (?:windows-x64|macos-arm64|operations) .+))$/m',
        str_replace("\r\n", "\n", $log), $actual);
    ensure($actual[1] === $lines && substr_count($log, 'Z Verified 16 installed and exported packages from the pinned catalog') === 1,
        'Log and callbacks differ');
    $rejected = rejectOperationsChanges($target, $input, $report, $inventory);
    ensure($rejected === 152, 'Incomplete negative checks');
    echo "Confirmed $target: 16 installed plugins, 111 observations, $rejected changed reports rejected\n";
    return compact('proof', 'input', 'report', 'checked', 'rejected');
}
