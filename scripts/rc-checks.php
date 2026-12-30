<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-artifacts.php';

const RC_PHP_WORKFLOW = 443651313;
const RC_OPTIONAL = ['sdk / web-probes', 'sdk / android-template / emulator', 'apple / preview'];

function rcJobPolicy(bool $php): array
{
    $policy = [];
    if ($php) {
        foreach (['8.4', '8.5', '8.6'] as $version) {
            $policy["phpunit ($version)"] = ['ubuntu-latest', ['Run php tests/dev-client.php',
                'Check candidate launchers, native requests and packaging', 'Run composer check']];
        }
        return $policy;
    }
    $checks = [
        'source' => ['Check workflow syntax and shell entry points', 'Parse the PowerShell scripts',
            'Verify candidate pins and public sources', 'Test locked dependencies and mobile callbacks with only loopback networking',
            'Check formatting of changed Rust modules'],
        'sdk / backend' => ['Test backend', 'Test installer archives, rollback and Unix link refusal',
            'Check NSH bindings against pinned sources'],
        'sdk / runtime' => ['Test embedded PHP, native callbacks and the HTTP server',
            'Verify NSH GPU views on an Xvfb software renderer'],
        'sdk / linux-build' => ['Build and validate plugins', 'Build embedded SDK', 'Inspect Linux runtime and watcher'],
        'sdk / android-template / build' => ['Pin candidate APK version and QR scanner dependency', 'Build counter APK',
            'Export dual-ABI Android SDK', 'Match both ABIs to the original binaries, source PHP and exported template'],
        'sdk / linux' => ['Test the Linux binaries from the release build', 'Include and exercise the Android builder',
            'Verify Surface Go bindings', 'Assemble both Android Web runtimes', 'Test CLI and updater',
            'Test native runtime in Xvfb', 'Exercise native service and class contracts', 'Stage public offline packages',
            'Package and test installation', 'Verify standalone AppInfo after relocation',
            'Verify public plugins and build Android launchers',
            'Verify all public project commands and artifacts'],
        'sdk / windows' => ['Verify cached archives and recovery before compiling the SDK',
            'Test per-user setup, recovery, shortcuts and uninstall',
            'Verify SDK rollback with persistent and transient Windows locks',
            'Test Windows release DLLs', 'Build SDK', 'Preserve compiled SDK before packaging',
            'Test embedded PHP CLI', 'Package, install and remove a Windows application',
            'Verify Authenticode with an ephemeral certificate', 'Package SDK and verify ZIP update and rollback',
            'Verify standalone AppInfo and sixteen installed plugins after relocation',
            'Verify offline installer, portable applications and DPAPI restart',
            'Test native classes and animation in a Windows window'],
        'apple / macos' => ['Test all signed macOS release libraries', 'Build SDK',
            'Verify Apple signing requirements and ad hoc macOS packaging', 'Launch native application', 'Package SDK',
            'Verify standalone AppInfo and sixteen installed plugins after relocation'],
        'apple / ios' => ['Validate all iOS plugin sources before building the runtime', 'Build iOS application',
            'Verify iOS archive layout and reject simulator signatures for distribution',
            'Launch iOS simulator application', 'Package interactive counter using the simulator smoke runtime',
            'Build and launch Surface Go on the iOS simulator',
            'Test twelve Go operations, preview and stateful reload on iPhone and iPad',
            'Verify both iOS simulator archives and match the recorded results'],
    ];
    foreach (['arm64-v8a', 'x86_64'] as $target) {
        $checks["sdk / android-web ($target)"] = ['Build web PHP CLI and verify symbols'];
    }
    foreach (['desktop', 'android'] as $suite) {
        $checks["sdk / installed ($suite)"] = ['Test the installed SDK and launchers with only loopback networking',
            'Verify the installed observations against their SDK and logs'];
    }
    foreach (['macos', 'ios'] as $target) {
        $checks["apple-plugins ($target)"] = ['Probe Apple plugins on the hosted machine or disposable simulator'];
    }
    $runners = ['sdk / backend' => 'ubuntu-24.04', 'sdk / runtime' => 'ubuntu-24.04'];
    foreach (RC_JOBS as [$job, $runner]) {
        $runners[$job] = $runner;
    }
    ensure(!array_diff_key($runners, $checks) && !array_diff_key($checks, $runners), 'Missing candidate job policy');
    foreach ($checks as $name => $steps) {
        $policy[$name] = [$runners[$name], $steps];
    }
    return $policy;
}

function rcPinnedSource(string $dir, string $sha): object
{
    return verifiedBuildSource($dir, $sha, false);
}

function integrationPinnedSource(string $dir, string $sha): object
{
    return verifiedBuildSource($dir, $sha, true);
}

function verifiedBuildSource(string $dir, string $sha, bool $integration): object
{
    ensure((bool) preg_match('/^[0-9a-f]{40}$/D', $sha), 'Supply the full candidate commit');
    $git = fn(...$args) => trim(output(['git', '--no-replace-objects', ...$args], $dir));
    $branch = $git('symbolic-ref', '--short', 'HEAD');
    ensure($git('rev-parse', '--verify', 'HEAD^{commit}') === $sha, 'Source HEAD changed');
    $tree = $git('rev-parse', '--verify', "$sha^{tree}");
    $pins = json_decode($git('show', "$sha:scripts/component-versions.json"), flags: JSON_THROW_ON_ERROR);
    $mirrors = preg_split('/\r?\n/', $git('ls-tree', '--name-only', "$sha:plugins"));
    $embedded = json_decode($git('show', "$sha:packages/versions.json"), true, flags: JSON_THROW_ON_ERROR);
    ensure($embedded === (array) readJson(ROOT . '/packages/versions.json'), 'Stale in-tree package pins');
    $paths = preg_split('/\r?\n/', $git('ls-tree', '-r', '--name-only', "$sha:packages"));
    $manifests = preg_grep('~^[a-z][a-z0-9-]+/composer\.json$~D', $paths);
    $folders = array_map('dirname', $manifests);
    ensure(count($folders) === count($embedded) && !array_diff($folders, array_keys(inTreePlugins())), 'Stale in-tree sources');
    $plugins = [...$mirrors, ...$folders];
    $version = $integration
        ? validateIntegration($branch, $sha, $pins, $plugins)
        : validateCandidate($branch, $pins, $plugins);
    ensure($pins == readJson(__DIR__ . '/component-versions.json'), 'Stale local version pins');
    $identity = compact('sha', 'tree', 'branch', 'version') + ['repository' => RC_REPO, 'repository_id' => RC_REPO_ID];
    if ($integration) {
        $identity += ['channel' => 'integration', 'sdk' => $pins->sdk, 'distributable' => false];
    }
    return (object) $identity;
}

function rcVerifyRun(object $source, int $id, object $run, array $jobs, bool $php = false): object
{
    [$name, $workflow] = $php ? ['php-tests', RC_PHP_WORKFLOW] : ['rc', RC_WORKFLOW];
    rcRepository($run);
    ensure($id > 0 && $run->id === $id && $run->workflow_id === $workflow && $run->path === ".github/workflows/$name.yml"
        && $run->status === 'completed' && $run->conclusion === 'success' && $run->event === 'push'
        && $run->head_sha === $source->sha && $run->head_commit->id === $source->sha && $run->head_commit->tree_id === $source->tree
        && $run->head_branch === $source->branch && is_int($run->run_attempt) && $run->run_attempt > 0, "Unverified $name run");
    $required = rcJobPolicy($php);
    $proof = $ids = $seen = [];
    foreach ($jobs as $job) {
        $key = $job->name;
        ensure(is_int($job->id) && $job->id > 0 && !isset($ids[$job->id]) && !isset($seen[$key]), "Duplicate or invalid job: $key");
        $ids[$job->id] = $seen[$key] = true;
        ensure($job->run_id === $id && $job->head_sha === $source->sha && $job->status === 'completed'
            && is_int($job->run_attempt) && $job->run_attempt > 0 && $job->run_attempt <= $run->run_attempt,
            "Job outside this workflow: $key");
        if (!isset($required[$key])) {
            ensure(!$php && in_array($key, RC_OPTIONAL, true) && $job->conclusion === 'skipped', "Unexpected job: $key");
            continue;
        }
        [$runner, $checks] = $required[$key];
        ensure($job->labels === [$runner] && $job->runner_group_id === 0 && $job->runner_group_name === 'GitHub Actions'
            && $job->conclusion === 'success', "Expected a passing GitHub-hosted job: $key");
        foreach ($checks as $step) {
            $item = rcOne($job->steps, $step);
            ensure($item->status === 'completed' && $item->conclusion === 'success', "Failed or skipped: $step");
        }
        $row = rcFields($job, ['id', 'run_attempt', 'started_at', 'completed_at', 'conclusion']);
        $row->runner = $runner;
        $row->checks = $checks;
        $proof[$key] = $row;
    }
    ensure(!array_diff_key($required, $proof), 'Missing workflow jobs');
    return (object) ['id' => $id, 'workflow' => $workflow, 'attempt' => $run->run_attempt, 'jobs' => (object) $proof];
}

function rcFetchRun(object $source, int $id, bool $php = false, ?callable $get = null): object
{
    $get ??= rcGet(...);
    $run = $get("runs/$id");
    $jobs = rcList($get("runs/$id/jobs?filter=latest&per_page=100"), 'jobs');
    return rcVerifyRun($source, $id, $run, $jobs, $php);
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    [$snapshot, $sha] = array_splice($argv, 1, 2);
    $args = options(['php', 'rc', 'report'], ['php-only']);
    ensure(!isset($args[0]) && isset($args['php'], $args['report']) && (isset($args['rc']) !== isset($args['php-only'])),
        'Supply snapshot, SHA, --php ID, --rc ID or --php-only and --report');
    $source = rcPinnedSource($snapshot, $sha);
    $result = ['schema' => 1, 'source' => $source, 'php' => rcFetchRun($source, rcNumber($args['php']), true)];
    if (isset($args['rc'])) {
        $result['candidate'] = rcFetchRun($source, rcNumber($args['rc']));
    }
    $raw = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    $out = fopen($args['report'], 'xb');
    ensure(fwrite($out, $raw) === strlen($raw) && fclose($out), 'Cannot write workflow report');
    echo $sha, ' ', count((array) $result['php']->jobs), ' PHP jobs; ', count((array) ($result['candidate']->jobs ?? [])),
        " native workflow jobs\nWorkflow report SHA-256: ", hash('sha256', $raw), "\n";
}
