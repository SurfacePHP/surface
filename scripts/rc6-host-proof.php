<?php

declare(strict_types=1);

// Review only native observations: a CLI check or an accepted URI alone
// cannot establish delivery to the registered handler.
function hostKit(string $target, object $input): object
{
    [$count, $bytes] = match ($target) {
        'linux-x64' => [199, 263928307],
        'windows-x64' => [182, 123379681],
        'macos-arm64' => [190, 85469473],
    };
    $pin = readJson(__DIR__ . '/rc6-deliveries.json')->$target;
    ensure($input->platform === $target && $input->id === $pin->run && $input->revision === $pin->revision
        && $input->jobId === $pin->job && $input->origin->id === $pin->artifact
        && $input->origin->digest === "sha256:$pin->digest" && $input->digest === $pin->report
        && rcHash($input->logHash) && $input->archive->name === "SurfacePHP-1.0.0-rc.6-$target.zip"
        && $input->archive->sha256 === $pin->archive && $input->archive->checksums === $pin->checksums
        && $input->archive->files === $count && $input->archive->bytes === $bytes, 'Unexpected desktop kit');
    return $pin;
}

function hostObservations(string $target, object $input, object $report): array
{
    $pin = hostKit($target, $input);
    $linux = $target === 'linux-x64';
    $fixture = $linux ? 'rc6-host.php' : 'rc6-callback.php';
    ensure(in_array($report->fixture, rcSourceHashes(__DIR__ . "/$fixture", $target === 'windows-x64'), true),
        'Different desktop application');
    if ($linux) {
        $uris = ['http://127.0.0.1:18765/check?source=kit', 'mailto:demo@example.invalid?subject=Demo&body=A%20%26%20B',
            'sms:+12025550123', 'tel:+12025550123'];
        $rows = $report->observations;
        ensure(is_array($rows) && array_keys($rows) === [0, 1] && $rows[0] == $rows[1], 'Expected two matching GTK launches');
        foreach ($rows as $row) {
            ensure((array) $row->info === ['value' => null, 'error' => null]
                && preg_match('~^/data/[a-zA-Z0-9][a-zA-Z0-9._-]*$~D', $row->directory)
                && $row->received === $uris, 'Different XDG dispatch or profile');
        }
    } else {
        ensure($report->os === $target && $report->archive === $pin->archive && rcHash($report->binary)
            && is_array($report->results) && array_keys($report->results) === [0, 1], 'Wrong desktop export');
        foreach ($report->results as $index => $row) {
            ensure($row->pass === $index + 1 && $row->metadata === false && $row->directory === 'isolated'
                && $row->storage === ($index ? 'restored and removed' : 'created')
                && $row->accepted === true && $row->received === true, 'Incomplete browser or storage proof');
        }
    }
    return ['target' => $target, 'archive' => $pin->archive, 'launches' => 2, 'metadata' => 'unavailable',
        'directory' => 'created, restored and removed marker',
        'delivered' => $linux ? ['web', 'email', 'phone', 'sms'] : ['web']];
}

function rejectHostChanges(string $target, object $input, object $report): int
{
    $changes = [
        static fn($i, $r) => $i->platform = 'ios',
        static fn($i, $r) => $i->archive->sha256 = str_repeat('0', 64),
        static fn($i, $r) => $i->archive->checksums = str_repeat('0', 64),
        static fn($i, $r) => $i->origin->id++,
        static fn($i, $r) => $i->digest = $i->archive->sha256,
        static fn($i, $r) => $r->fixture = $i->digest,
    ];
    if ($target === 'linux-x64') {
        $changes[] = static fn($i, $r) => array_pop($r->observations);
        $changes[] = static fn($i, $r) => $r->observations[0]->directory = $r->observations[1]->directory = '/data/..';
        $changes[] = static fn($i, $r) => $r->observations[0]->info->error = $r->observations[1]->info->error = 'failed';
        foreach (range(0, 3) as $index) {
            $changes[] = static fn($i, $r) => $r->observations[0]->received[$index] = $r->observations[1]->received[$index] = 'wrong';
        }
    } else {
        $changes[] = static fn($i, $r) => $r->os = 'linux-x64';
        $changes[] = static fn($i, $r) => $r->results[1] = $r->results[0];
        $changes[] = static fn($i, $r) => $r->results[1]->storage = 'created';
        $changes[] = static fn($i, $r) => $r->results[0]->metadata = true;
        $changes[] = static fn($i, $r) => $r->results[0]->directory = 'shared';
        $changes[] = static fn($i, $r) => $r->results[0]->accepted = false;
        $changes[] = static fn($i, $r) => $r->results[1]->received = false;
    }
    foreach ($changes as $change) {
        [$i, $r] = json_decode(json_encode([$input, $report], JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $change($i, $r);
        try {
            hostObservations($target, $i, $r);
        } catch (RuntimeException) {
            continue;
        }
        throw new LogicException("Changed $target result accepted");
    }
    return count($changes);
}

function hostProof(string $target, string $root): array
{
    $linux = $target === 'linux-x64';
    $runner = match ($target) {
        'linux-x64' => 'ubuntu-24.04',
        'macos-arm64' => 'macos-15',
        'windows-x64' => 'windows-2022',
    };
    [$id, $sha, $tree, $kind, $steps] = $linux
        ? [52637150678, '1cd29d40a0bb6e4f6aa24f87b927ccbc6a9d5c56', '6ee5a55ef1b86f1d907a034c3a743fa2a0fd8e0d', 'clean',
            ['Verify the archive producer and extract both ZIP layers into a fresh workspace',
                'Run the documented Linux commands with only loopback networking']]
        : [52633119363, '4cedf28e37ea9caf017f7deac3c7856970f38923', '2679f52bf365f5fdd4a318c0fa9e6c28dc777179', 'desktop',
            ['Verify public kit and inputs', 'Install, add packages, export and move the inputs',
                'Observe NSH dispatch and loopback HTTP in two real launches']];
    $branch = 'ci/verify-rc6';
    [$run, $job, $items] = originalJob((object) compact('sha', 'tree', 'branch'), $id, "$kind ($target)", $runner, $steps);
    $name = "$kind-$target-$job->run_attempt";
    $item = rcOne($items, $name);
    $origin = $item->workflow_run;
    ensure($origin->id === $id && $origin->head_sha === $sha && $origin->head_branch === $branch
        && $origin->repository_id === RC_REPO_ID && $origin->head_repository_id === RC_REPO_ID
        && !$item->expired && $item->size_in_bytes > 0 && $item->size_in_bytes < 1048576
        && preg_match('/^sha256:[a-f0-9]{64}$/D', $item->digest), 'Wrong desktop artifact');
    $proof = (object) ['schema' => 2, 'repository' => RC_REPO, 'repository_id' => RC_REPO_ID,
        'branch' => $branch, 'sha' => $sha, 'tree' => $tree, 'run' => $id, 'workflow' => $run->workflow_id,
        'job' => rcFields($job, ['id', 'name', 'run_attempt', 'labels', 'runner_id', 'started_at', 'completed_at', 'conclusion']),
        'artifact' => rcFields($item, ['id', 'name', 'digest', 'size_in_bytes', 'created_at'])];
    $log = rcApi("jobs/$job->id/logs");
    $proof->job->logSha256 = rcVerifyUpload($proof, $log);
    $dir = downloadVerified($proof, "$root/$name");
    $input = readJson("$dir/input.json");
    $file = $linux ? 'links/host.json' : 'desktop.json';
    foreach ($proof->files as $path => $_) {
        ensure(in_array($path, ['input.json', $file], true) || ($linux && preg_match(
            '~^(?:device/results\.json|studio/observations\.json|shortcut/(?:events\.json|[a-z]+\.png))$~D', $path)),
            "Unexpected host proof file: $path");
    }
    if ($linux) {
        $events = readJson("$dir/shortcut/events.json");
        $rgb = $events->pixels;
        ensure($events->status === 'PASS' && $events->events->recorded === 'Recorded: ctrl+k'
            && $rgb->observed === $rgb->references->correct && $rgb->observed !== $rgb->references->incorrect
            && $rgb->observed !== $rgb->empty && rcHash($rgb->observed)
            && str_contains($log, "Shortcut RGB: $rgb->observed, ctrl+k=$rgb->observed, ctri+k={$rgb->references->incorrect}"),
            'Unexpected shortcut references');
        foreach (['initial', 'focused', 'recorded', 'cleared', 'correct', 'incorrect'] as $shot) {
            ensure(isset($proof->files->{"shortcut/$shot.png"}), "Missing shortcut screenshot: $shot");
        }
    }
    $report = readJson("$dir/$file");
    $checked = hostObservations($target, $input, $report);
    $log = str_replace("\r\n", "\n", $log);
    foreach ([1, 2] as $pass) {
        $line = $linux ? "PASS $pass: four GTK deliveries, directory, metadata unavailable"
            : "Launch $pass: callbacks=[\"directory\",\"info\",\"web\"] HTTP=1 running=0";
        ensure(substr_count($log, " $line\n") === 1, "Missing native pass $pass");
    }
    $rejected = rejectHostChanges($target, $input, $report);
    ensure($rejected === 13, 'Incomplete negative checks');
    echo "Verified $target: two launches, $rejected altered reports rejected\n";
    return compact('proof', 'input', 'report', 'checked', 'rejected');
}
