<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-kit.php';

// The caller pins the source and run IDs before starting the observer.
// Only the corresponding public GitHub-hosted executions can supply files.
final class HostedBuild
{
    private const WORKFLOWS = [
        'php' => [RC_PHP_WORKFLOW, 'php-tests', 'push'],
        'sdk' => [RC_WORKFLOW, 'rc', 'push'],
        'plugins' => [470483903, 'v1-plugins', 'push'],
        'go' => [446470113, 'android-native', 'workflow_dispatch'],
        'web' => [446470115, 'native-sdk', 'workflow_dispatch'],
        'profiles' => [460705971, 'desktop-probes', 'workflow_dispatch'],
    ];
    private array $runs = [];
    private array $history = [];
    private array $artifacts = [];
    public readonly bool $integration;

    public function __construct(
        public readonly object $source,
        public readonly object $pins,
        private readonly Closure $get,
        private readonly ?int $observer = null,
        private readonly ?int $rehearsal = null,
    ) {
        $keys = array_keys(self::WORKFLOWS);
        $ids = [];
        ensure($source->sha === $pins->sha && $source->tree === $pins->tree && rcHash($pins->catalog)
            && !array_diff(array_keys((array) $pins), [...$keys, 'sha', 'tree', 'catalog']), 'Wrong observer inputs');
        foreach ($keys as $key) {
            $id = $pins->$key;
            ensure(is_int($id) && $id > 0 && !isset($ids[$id]), "Expected a distinct run: $key");
            $ids[$id] = true;
        }
        ensure($observer === null || ($observer > 0 && !isset($ids[$observer])), 'Expected a separate observer run');
        ensure($rehearsal === null || ($observer !== null && $rehearsal > 0 && $rehearsal !== $observer
            && !isset($ids[$rehearsal])), 'Expected a separate rehearsal run and its observer');
        $this->integration = $source->branch === 'ci/v1-integration';
        $components = readJson(__DIR__ . '/component-versions.json');
        $plugins = array_keys((array) $components->plugins);
        if ($this->integration) {
            ensure($source->version === validateIntegration($source->branch, $source->sha, $components, $plugins)
                && $source->channel === 'integration' && $source->sdk === $components->sdk && $source->distributable === false,
                'Wrong integration identity');
        } else {
            ensure($source->version === validateCandidate($source->branch, $components, $plugins)
                && !property_exists($source, 'channel'), 'Wrong candidate identity');
        }
    }

    public function run(string $key, ?int $attempt = null): object
    {
        if ($key === 'observer' || $key === 'rehearsal') {
            $id = $key === 'observer' ? $this->observer : $this->rehearsal;
            ensure($id !== null, "Missing $key run");
            [$workflow, $file, $event] = self::WORKFLOWS['profiles'];
        } else {
            [$workflow, $file, $event] = self::WORKFLOWS[$key];
            $id = $this->pins->$key;
        }
        $path = "runs/$id" . ($attempt === null ? '' : "/attempts/$attempt");
        $run = $this->runs[$path] ??= ($this->get)($path);
        rcRepository($run);
        ensure($run->id === $id && $run->head_sha === $this->source->sha && $run->head_commit->id === $this->source->sha
            && $run->head_commit->tree_id === $this->source->tree && $run->head_branch === $this->source->branch
            && $run->event === $event && $run->workflow_id === $workflow && $run->path === ".github/workflows/$file.yml"
            && is_int($run->run_attempt) && $run->run_attempt >= 1 && $run->run_attempt <= 10
            && $run->status === 'completed' && ($attempt === null ? $run->conclusion === 'success' : $run->run_attempt === $attempt),
            "Wrong producer or incomplete run: $key");
        return $run;
    }

    public function inputDigest(): string
    {
        $pins = (array) $this->pins;
        ksort($pins, SORT_STRING);
        return hash('sha256', json_encode($pins, JSON_THROW_ON_ERROR));
    }

    public function latest(string $key): array
    {
        $id = $this->run($key)->id;
        return $this->history[$id]['latest'] ??= rcList(($this->get)("runs/$id/jobs?filter=latest&per_page=100"), 'jobs');
    }

    public function job(string $key, string $name, string $runner, array $checks): object
    {
        $run = $this->run($key);
        $id = $run->id;
        $job = rcOne($this->latest($key), $name);
        $seen = [];
        $execution = rcFields($job, ['name', 'steps', 'started_at', 'completed_at', 'runner_id', 'runner_name']);
        for ($attempt = $run->run_attempt; $attempt >= 1; --$attempt) {
            if ($attempt < $run->run_attempt) {
                $this->run($key, $attempt);
                $jobs = $this->history[$id][$attempt] ??= rcList(($this->get)("runs/$id/attempts/$attempt/jobs?per_page=100"), 'jobs');
                $job = rcOne($jobs, $name);
            }
            ensure(is_int($job->id) && $job->id > 0 && !isset($seen[$job->id]) && $job->run_attempt === $attempt
                && $job->run_id === $id && $job->head_sha === $this->source->sha && $job->head_branch === $this->source->branch
                && $job->labels === [$runner] && $job->status === 'completed' && $job->conclusion === 'success'
                && $job->runner_group_name === 'GitHub Actions' && is_int($job->runner_id) && $job->runner_id > 0
                && $job->runner_name !== '' && rcFields($job, array_keys((array) $execution)) == $execution,
                "Unverified or inconsistent execution: $name");
            $seen[$job->id] = true;
            $start = rcTimestamp($job->started_at);
            $end = rcTimestamp($job->completed_at);
            $created = rcTimestamp($job->created_at);
            ensure($start <= $end && (!isset($later) || $created < $later), "Invalid execution times: $name");
            if ($job->runner_group_id === 0) {
                break;
            }
            ensure($job->runner_group_id === null && $created > $end, "Invalid copied job: $name");
            $later = $created;
        }
        ensure($attempt >= 1 && $created <= $start, "No original execution: $name");
        foreach ($checks as $step) {
            $item = rcOne($job->steps, $step);
            ensure($item->status === 'completed' && $item->conclusion === 'success', "Missing step: $step");
        }
        return $job;
    }

    public function upload(string $key, object $job, string $name): object
    {
        $id = $this->run($key)->id;
        $items = $this->artifacts[$id] ??= rcList(($this->get)("runs/$id/artifacts?per_page=100"), 'artifacts');
        $item = rcOne(array_filter($items, fn($file) => rcTimestamp($file->created_at) >= rcTimestamp($job->started_at)
            && rcTimestamp($file->created_at) <= rcTimestamp($job->completed_at)), $name);
        $origin = $item->workflow_run;
        ensure($job->run_id === $id && $origin->id === $id && $origin->head_sha === $this->source->sha
            && $origin->head_branch === $this->source->branch && $origin->head_repository_id === RC_REPO_ID
            && $origin->repository_id === RC_REPO_ID && $item->expired === false && is_int($item->id) && $item->id > 0
            && is_int($item->size_in_bytes) && $item->size_in_bytes > 0 && $item->size_in_bytes <= RC_LIMIT
            && preg_match('/^sha256:[a-f0-9]{64}$/D', $item->digest), "Different upload: $name");
        return $item;
    }

    public function sdkReceipt(string $name): object
    {
        [$producer, $runner] = RC_JOBS[$name];
        $job = $this->job('sdk', $producer, $runner, rcJobPolicy(false)[$producer][1]);
        $item = $this->upload('sdk', $job, $name);
        $metadata = $this->integration ? integrationMetadata(...) : rcMetadata(...);
        return $metadata($this->pins->sdk, $this->source->sha, $name, $this->run('sdk'), [$job], [$item],
            readJson(__DIR__ . '/component-versions.json'));
    }
}

function verifyPlans(): array
{
    $plans = [
        'php' => rcJobPolicy(true),
        'sdk' => rcJobPolicy(false),
        'plugins' => [
            'catalogs' => ['ubuntu-24.04', ['Run php -d date.timezone=UTC scripts/package-catalog.php delivery/catalog --group mirrors --dev-client tools/local-dev-client']],
            'mobile (macos-15, ios, aarch64-apple-ios-sim)' => ['macos-15', [
                'Install supported candidates and test the two-launch fixture', 'Test both launches on the iPhone simulator',
                'Verify media operations in a separate application container', 'Preserve media callbacks and rendered output']],
            'mobile (ubuntu-24.04, android, x86_64-linux-android)' => ['ubuntu-24.04', [
                'Install supported candidates and test the two-launch fixture', 'Test persistence and simulated battery transitions on Android',
                'Verify media operations in a separate application container', 'Preserve media callbacks and rendered output']],
        ],
        'go' => [
            'build' => ['ubuntu-24.04', ['Run php tests/repack-go.php', 'Build counter APK',
                'Build hardware plugin probe', 'Build Surface Go']],
            'emulator' => ['ubuntu-24.04', ['Stage the preview server with the runner PHP CLI',
                'Test Android lifecycle and optional Go pairing on one emulator', 'Verify plugin operations on emulator']],
        ],
        'web' => [
            'web-probes (macos-15)' => ['macos-15', ['Run swiftc tests/web-frameworks/WebProbe.swift -o "$RUNNER_TEMP/WebProbe"']],
            'web-probes (windows-2022)' => ['windows-2022', ['Run dotnet build tests/web-frameworks/windows -o "$env:RUNNER_TEMP\probe"']],
        ],
    ];
    foreach (PUBLIC_SUITES as $suite => $_) {
        $steps = ['Check the public Linux SDK producer and exact commit', 'Prepare test dependencies',
            'Test the public release in a disposable loopback namespace'];
        if ($suite === 'plugins' || $suite === 'android-plugins') {
            $steps[] = 'Check plugin captures before upload';
        }
        if ($suite === 'plugins') {
            $steps[] = 'Preserve GTK picker frames and standalone document callbacks';
        } elseif ($suite === 'android-native') {
            $steps[] = 'Preserve emulator transitions separately from the profile manifest';
        } elseif ($suite === 'android-plugins') {
            $steps[] = 'Preserve the two Android plots and their build and launch records';
            $steps[] = 'Preserve contact and calendar transitions and local provider results';
        }
        $plans['profiles']["public-kit ($suite)"] = ['ubuntu-24.04', $steps];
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
        $plans['plugins']["packages ($runner, $os, $lib)"] = [$runner, $checks];
    }
    return $plans;
}

function runProof(HostedBuild $build): array
{
    $optional = [
        'sdk' => RC_OPTIONAL,
        'web' => ['android-template', 'windows', 'runtime', 'backend', 'linux-build', 'linux', 'installed', 'android-web'],
        'profiles' => ['native', 'verify', 'rehearse', 'confirm'],
    ];
    $source = $build->source;
    $ids = $proof = [];
    $count = 0;
    foreach (verifyPlans() as $key => $plan) {
        $run = $build->run($key);
        $id = $run->id;
        $latest = $build->latest($key);
        $skips = $optional[$key] ?? [];
        ensure(count($latest) === count($plan) + count($skips), "Unexpected job set: $id");
        $originals = $jobs = [];
        foreach ($skips as $name) {
            $skip = rcOne($latest, $name);
            ensure($skip->run_id === $id && $skip->head_sha === $source->sha && $skip->conclusion === 'skipped',
                "Unexpected conditional job: $name");
            $originals[] = $skip;
        }
        foreach ($plan as $name => [$runner, $checks]) {
            $job = $build->job($key, $name, $runner, $checks);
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
        if ($key === 'sdk' || $key === 'php') {
            $proof[$key] = rcVerifyRun($source, $id, $run, $originals, $key === 'php');
        }
        $proof['runs'][$id] = ['workflow' => $run->workflow_id, 'attempt' => $run->run_attempt, 'jobs' => $jobs, 'skipped' => $skips];
        $count += count($jobs);
        echo "$id: ", count($jobs), " required jobs verified on attempt $run->run_attempt\n";
    }
    ensure($count === 38, 'Incomplete required workflow coverage');
    echo "$count required jobs across six workflows\n";
    return $proof;
}
