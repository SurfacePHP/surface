<?php

declare(strict_types=1);

// Verify the six required workflows on the exact candidate. A copied job
// must resolve to the same earlier execution, including every step and time.
function runProof(object $source): array
{
    $php = rcFetchRun($source, 52613453436, true);
    $count = count((array) $php->jobs);
    $plans = [
        PRODUCER => rcJobPolicy(false),
        PLUGINS_RUN => [
            'catalogs' => ['ubuntu-24.04', null],
            'mobile (macos-15, ios, aarch64-apple-ios-sim)' => ['macos-15', null],
            'mobile (ubuntu-24.04, android, x86_64-linux-android)' => ['ubuntu-24.04', null],
        ],
        GO_RUN => [
            'build' => ['ubuntu-24.04', ['Run php tests/repack-go.php', 'Build counter APK',
                'Build hardware plugin probe', 'Build Surface Go']],
            'emulator' => ['ubuntu-24.04', ['Stage the preview server with the runner PHP CLI',
                'Test Android lifecycle and optional Go pairing on one emulator', 'Verify plugin operations on emulator']],
        ],
        WEB_RUN => [
            'web-probes (macos-15)' => ['macos-15', ['Run swiftc tests/web-frameworks/WebProbe.swift -o "$RUNNER_TEMP/WebProbe"']],
            'web-probes (windows-2022)' => ['windows-2022', ['Run dotnet build tests/web-frameworks/windows -o "$env:RUNNER_TEMP\probe"']],
        ],
    ];
    $optional = [
        PRODUCER => RC_OPTIONAL,
        WEB_RUN => ['android-template', 'windows', 'runtime', 'backend', 'linux-build', 'linux', 'installed', 'android-web'],
        PROFILE_RUN => ['native'],
    ];
    foreach (PUBLIC_SUITES as $suite => $_) {
        $plans[PROFILE_RUN]["public-kit ($suite)"] = ['ubuntu-24.04', null];
    }
    foreach ([
        ['ubuntu-24.04', 'linux', 'libsurface_plugin_battery.so'],
        ['macos-15', 'macos', 'libsurface_plugin_battery.dylib'],
        ['windows-2022', 'windows', 'surface_plugin_battery.dll'],
    ] as [$runner, $os, $lib]) {
        $checks = ['Run composer install --no-dev --no-interaction --prefer-dist',
            "Run php -d ffi.enable=1 tests/package-abi.php \"$lib\" battery",
            $os === 'macos' ? 'Run for package in battery path-provider timezone audio-recorder sensors geocoding image-cropper printing in-app-review; do'
                : 'Run cargo test --locked'];
        if ($os === 'linux') {
            $checks[] = 'Run sudo apt-get update -qq';
        }
        $plans[PLUGINS_RUN]["packages ($runner, $os, $lib)"] = [$runner, $checks];
    }
    $proof = ['php' => $php];
    $ids = [];
    foreach ($plans as $id => $plan) {
        $latest = rcList(rcGet("runs/$id/jobs?filter=latest&per_page=100"), 'jobs');
        $skips = $optional[$id] ?? [];
        ensure(count($latest) === count($plan) + count($skips), "Unexpected job set: $id");
        $originals = $jobs = [];
        foreach ($skips as $name) {
            $skip = rcOne($latest, $name);
            ensure($skip->run_id === $id && $skip->head_sha === $source->sha && $skip->conclusion === 'skipped',
                "Unexpected conditional job: $name");
            $originals[] = $skip;
        }
        foreach ($plan as $name => [$runner, $checks]) {
            [$run, $job] = originalJob($source, $id, $name, $runner, $checks);
            $copy = rcOne($latest, $name);
            ensure($run->conclusion === 'success' && $run->status === 'completed' && $run->head_commit->id === $source->sha
                && $copy->run_id === $id && $copy->run_attempt === $run->run_attempt && $copy->head_sha === $source->sha
                && $copy->conclusion === 'success' && $copy->steps == $job->steps && $copy->runner_id === $job->runner_id
                && $copy->started_at === $job->started_at && $copy->completed_at === $job->completed_at
                && !isset($ids[$job->id]), "Changed latest execution: $name");
            $ids[$job->id] = true;
            $originals[] = $job;
            $row = rcFields($job, ['id', 'run_attempt', 'runner_id', 'labels', 'started_at', 'completed_at']);
            $row->latestId = $copy->id;
            $row->steps = array_values(array_map(fn($s) => $s->name, array_filter($job->steps, fn($s) => $s->conclusion === 'success')));
            $jobs[$name] = $row;
        }
        if ($id === PRODUCER) {
            $proof['candidate'] = rcVerifyRun($source, $id, $run, $originals);
        }
        $proof['runs'][$id] = ['workflow' => $run->workflow_id, 'attempt' => $run->run_attempt, 'jobs' => $jobs, 'skipped' => $skips];
        $count += count($jobs);
        echo "$id: ", count($jobs), " required jobs verified on attempt $run->run_attempt\n";
    }
    ensure($count === 38, 'Incomplete required workflow coverage');
    echo "$count required jobs across six workflows\n";
    return $proof;
}
