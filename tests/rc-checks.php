<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';

[, $source, $run] = rcFixture();
$jobs = rcFixtureJobs($source);
$verify = fn(array $rows) => rcVerifyRun($source, 42, $run, array_values($rows));
$proof = $verify($jobs);
ensure(
    count((array) $proof->jobs) === 15
    && $proof->jobs->{'sdk / windows'}->runner === 'windows-2022'
    && isset(
        $proof->jobs->{'sdk / installed (desktop)'},
        $proof->jobs->{'sdk / installed (android)'},
        $proof->jobs->{'sdk / runtime'},
        $proof->jobs->{'apple / ios'},
    ),
    'Missing job coverage',
);
foreach ([
    ['conclusion' => 'failure'],
    ['status' => 'in_progress'],
    ['event' => 'workflow_dispatch'],
    ['head_branch' => 'main'],
    ['workflow_id' => RC_PHP_WORKFLOW],
    ['head_sha' => str_repeat('e', 40)],
    ['head_commit' => rcChange($run->head_commit, ['tree_id' => str_repeat('0', 40)])],
    ['repository' => rcChange($run->repository, ['private' => true])],
    ['head_repository' => rcChange($run->head_repository, ['id' => 0])],
] as $change) {
    rcRefuse(fn() => rcVerifyRun($source, 42, rcChange($run, $change), $jobs));
}
$ios = $jobs['apple / ios'];
foreach ([
    'Test twelve Go operations, preview and stateful reload on iPhone and iPad',
    'Verify both iOS simulator archives and match the recorded results',
] as $required) {
    $steps = array_filter($ios->steps, fn($step) => $step->name !== $required);
    rcRefuse(fn() => $verify([$ios->name => rcChange($ios, ['steps' => $steps])] + $jobs), $required);
}
$windows = $jobs['sdk / windows'];
foreach ([
    'Test per-user setup, recovery, shortcuts and uninstall',
    'Verify SDK rollback with persistent and transient Windows locks',
    'Package, install and remove a Windows application',
    'Verify Authenticode with an ephemeral certificate',
] as $required) {
    $steps = array_filter($windows->steps, fn($step) => $step->name !== $required);
    rcRefuse(fn() => $verify([$windows->name => rcChange($windows, ['steps' => $steps])] + $jobs), $required);
}
$count = 0;
foreach ($jobs as $name => $job) {
    if (in_array($name, RC_OPTIONAL, true)) {
        rcRefuse(fn() => $verify([$name => rcChange($job, ['conclusion' => 'success'])] + $jobs), 'Unexpected job');
        continue;
    }
    $other = array_diff_key($jobs, [$name => true]);
    $first = reset($other);
    rcRefuse(fn() => $verify($other), 'Missing workflow jobs');
    foreach ([
        ['status' => 'queued'],
        ['conclusion' => 'skipped'],
        ['labels' => ['self-hosted']],
        ['runner_group_id' => 1],
        ['run_attempt' => 3],
        ['run_id' => 1],
        ['head_sha' => str_repeat('d', 40)],
        ['id' => $first->id],
        ['name' => $first->name],
    ] as $change) {
        rcRefuse(fn() => $verify([$name => rcChange($job, $change)] + $other));
    }
    foreach ($job->steps as $step) {
        ++$count;
        foreach (['failure', 'skipped'] as $status) {
            $step->conclusion = $status;
            rcRefuse(fn() => $verify($jobs), $step->name);
            $step->conclusion = 'success';
        }
    }
}
rcRefuse(fn() => $verify([...$jobs, rcChange($windows, ['id' => 200, 'name' => 'other'])]), 'Unexpected job');
$duplicate = clone $jobs['source'];
$duplicate->steps[] = $duplicate->steps[0];
rcRefuse(fn() => $verify(['source' => $duplicate] + $jobs), 'Expected exactly one');
rcRefuse(fn() => rcFetchRun($source, 42, false, fn($url) => (
    $url === 'runs/42' ? $run : (object) ['jobs' => $jobs, 'total_count' => count($jobs) + 1]
)), 'Incomplete jobs inventory');
$php = rcChange($run, ['path' => '.github/workflows/php-tests.yml', 'workflow_id' => RC_PHP_WORKFLOW]);
$matrix = rcFixtureJobs($source, true);
$check = fn($rows) => rcVerifyRun($source, 42, $php, array_values($rows), true);
ensure(
    array_keys((array) $check($matrix)->jobs) === ['phpunit (8.4)', 'phpunit (8.5)', 'phpunit (8.6)'],
    'PHP matrix changed',
);
foreach ($matrix as $name => $job) {
    rcRefuse(fn() => $check(array_diff_key($matrix, [$name => true])), 'Missing workflow jobs');
}
rcRefuse(fn() => $check($jobs), 'Unexpected job');
echo "PASS: 15 required jobs, $count mandatory steps, optional jobs, run identity, pagination and three PHP versions\n";
