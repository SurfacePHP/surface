<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-source.php';
require_once __DIR__ . '/rc-archive.php';

const RC_REPO = 'SurfacePHP/surface';
const RC_REPO_ID = 1486497706;
const RC_WORKFLOW = 468184542;
const RC_JOBS = [
    'rc-catalog' => ['source', 'ubuntu-24.04', 'catalog.tar'],
    'rc-web-arm64-v8a' => ['sdk / android-web (arm64-v8a)', 'ubuntu-24.04', 'web-cli.tar'],
    'rc-web-x86_64' => ['sdk / android-web (x86_64)', 'ubuntu-24.04', 'web-cli.tar'],
    'linux-build' => ['sdk / linux-build', 'ubuntu-24.04', 'linux-build.tar'],
    'android-template' => ['sdk / android-template / build', 'ubuntu-24.04', 'android-template.tar'],
    'android-apks' => ['sdk / android-template / build', 'ubuntu-24.04', null],
    'linux-sdk' => ['sdk / linux', 'ubuntu-24.04', null],
    'rc-installed-android' => ['sdk / installed (android)', 'ubuntu-24.04', null],
    'rc-installed-desktop' => ['sdk / installed (desktop)', 'ubuntu-24.04', null],
    'windows-unpackaged' => ['sdk / windows', 'windows-2022', null],
    'windows-sdk' => ['sdk / windows', 'windows-2022', null],
    'macos-native-smoke' => ['apple / macos', 'macos-15', null],
    'ios-native-smoke' => ['apple / ios', 'macos-15', null],
    'rc-ios-probes' => ['apple-plugins (ios)', 'macos-15', null],
    'rc-macos-probes' => ['apple-plugins (macos)', 'macos-15', null],
];

function rcOne(array $rows, string $name): object
{
    $items = array_values(array_filter($rows, fn($item) => $item->name === $name));
    ensure(count($items) === 1, "Expected exactly one $name");
    return $items[0];
}

function rcFields(object $row, array $names): object
{
    $result = new stdClass();
    foreach ($names as $name) {
        $result->$name = $row->$name;
    }
    return $result;
}

function rcRepository(object $run): void
{
    foreach ([$run->repository, $run->head_repository] as $repo) {
        ensure($repo->id === RC_REPO_ID && $repo->full_name === RC_REPO && $repo->private === false, 'Wrong source repository');
    }
}

function rcTimestamp(string $time): DateTimeImmutable
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $time, new DateTimeZone('UTC'));
    ensure($date && $date->format('Y-m-d\TH:i:s\Z') === $time, 'Invalid GitHub timestamp');
    return $date;
}

function rcMetadata(int $run, string $sha, string $name, object $workflow, array $jobs, array $artifacts, object $pins): object
{
    return buildMetadata($run, $sha, $name, $workflow, $jobs, $artifacts, $pins, false);
}

function integrationMetadata(int $run, string $sha, string $name, object $workflow, array $jobs, array $artifacts, object $pins): object
{
    return buildMetadata($run, $sha, $name, $workflow, $jobs, $artifacts, $pins, true);
}

function buildMetadata(int $run, string $sha, string $name, object $workflow, array $jobs, array $artifacts, object $pins, bool $integration): object
{
    $branch = $workflow->head_branch;
    $plugins = array_keys((array) $pins->plugins);
    $version = $integration
        ? validateIntegration($branch, $sha, $pins, $plugins)
        : validateCandidate($branch, $pins, $plugins);
    rcRepository($workflow);
    ensure($run > 0 && preg_match('/^[a-f0-9]{40}$/D', $sha) && isset(RC_JOBS[$name])
        && $workflow->id === $run && $workflow->path === '.github/workflows/rc.yml'
        && $workflow->workflow_id === RC_WORKFLOW && $workflow->event === 'push'
        && $workflow->head_sha === $sha && $workflow->head_commit->id === $sha
        && preg_match('/^[a-f0-9]{40}$/D', $workflow->head_commit->tree_id), 'Wrong candidate workflow');
    [$producer, $runner] = RC_JOBS[$name];
    $job = rcOne($jobs, $producer);
    ensure(is_int($job->id) && $job->id > 0 && $job->run_id === $run && $job->head_sha === $sha
        && $job->labels === [$runner] && $job->runner_group_id === 0 && $job->runner_group_name === 'GitHub Actions'
        && is_int($job->run_attempt) && $job->run_attempt > 0 && $job->run_attempt <= $workflow->run_attempt
        && $job->status === 'completed' && $job->conclusion === 'success', "Requires a successful job: $producer");
    $item = rcOne($artifacts, $name);
    $origin = $item->workflow_run;
    ensure($origin->head_sha === $sha && $origin->head_branch === $branch && $origin->id === $run
        && $origin->repository_id === RC_REPO_ID && $origin->head_repository_id === RC_REPO_ID, 'Unexpected artifact origin');
    ensure($item->expired === false && preg_match('/^sha256:[a-f0-9]{64}$/D', $item->digest)
        && is_int($item->size_in_bytes) && $item->size_in_bytes > 0 && $item->size_in_bytes <= RC_LIMIT
        && is_int($item->id) && $item->id > 0, 'Unavailable or unverifiable artifact');
    $created = rcTimestamp($item->created_at);
    ensure(rcTimestamp($job->started_at) <= $created && $created <= rcTimestamp($job->completed_at), 'Artifact outside producing job');
    $identity = compact('run', 'branch', 'sha', 'version');
    if ($integration) {
        $identity += ['channel' => 'integration', 'sdk' => $pins->sdk, 'distributable' => false];
    }
    return (object) ($identity + [
        'schema' => 2, 'repository' => RC_REPO, 'repository_id' => RC_REPO_ID, 'workflow' => RC_WORKFLOW,
        'tree' => $workflow->head_commit->tree_id,
        'job' => rcFields($job, ['id', 'name', 'run_attempt', 'labels', 'started_at', 'completed_at', 'conclusion', 'runner_group_name']),
        'artifact' => rcFields($item, ['id', 'name', 'size_in_bytes', 'digest', 'created_at']),
    ]);
}

function rcVerifyUpload(object $receipt, string $log): string
{
    $item = $receipt->artifact;
    $marker = "Artifact $item->name successfully finalized. Artifact ID $item->id";
    $link = 'Artifact download URL: https://github.com/' . RC_REPO . "/actions/runs/$receipt->run/artifacts/$item->id";
    $digest = 'SHA256 digest of uploaded artifact is ' . substr($item->digest, 7);
    $markers = $links = $i = 0;
    $last = $pos = $url = -100;
    $pending = false;
    for ($start = 0; $start < strlen($log); $start = $end + 1) {
        $end = strpos($log, "\n", $start);
        $end = $end === false ? strlen($log) : $end;
        $line = explode(' ', rtrim(substr($log, $start, $end - $start), "\r"), 2);
        $text = $line[1] ?? $line[0];
        // A single job can upload several artifacts. Never match a digest,
        // finalization or link across the boundary of another upload.
        if (str_starts_with($text, 'SHA256 digest of uploaded artifact is ')) {
            $last = $text === $digest ? $i : -100;
            $pending = false;
        } elseif (str_starts_with($text, 'Artifact ') && str_contains($text, ' successfully finalized. Artifact ID ')) {
            $pending = $text === $marker;
            if ($pending) {
                ++$markers;
                $pos = $i;
                ensure($pos - $last <= 5, 'Inconsistent upload digest');
            }
            $last = -100;
        } elseif (str_starts_with($text, 'Artifact download URL: ')) {
            if ($text === $link) {
                ensure($pending, 'Missing upload before artifact link');
                ++$links;
                $url = $i;
            }
            $pending = false;
            $last = -100;
        }
        ++$i;
    }
    ensure($markers === 1 && $links === 1 && $url > $pos && $url <= $pos + 5, 'Artifact not uploaded by the selected job');
    return hash('sha256', $log);
}

function rcValidateCatalog(string $data, object $pins): void
{
    $budget = new RcStream();
    $files = rcInventory($data, $budget);
    $index = readJson("$data/catalog/catalog.json");
    $packages = (array) $pins->plugins + ['dev-client' => $pins->{'dev-client'}];
    ensure($index->schema === 1 && $index->sdk === $pins->sdk && count($packages) === 85
        && count((array) $index->packages) === count($packages) && count($files) === count($packages) + 1, 'Incorrect public release catalog');
    foreach ($packages as $slug => $version) {
        $name = "surfacephp/$slug";
        $entry = $index->packages->$name;
        $relative = "catalog/packages/$slug-$version.zip";
        ensure($entry->version === $version && (array) $entry->native === [] && $files[$relative] === $entry->sha256,
            "Different package: $name");
        $path = "$data/$relative";
        $zip = new ZipArchive();
        ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, "Invalid package: $name");
        try {
            foreach (rcZipMembers($zip, true) as $member => [, , $size]) {
                if ($member === 'composer.json') {
                    ensure($size <= 1048576, 'Oversized Composer manifest');
                }
            }
            $manifest = json_decode($zip->getFromName('composer.json'), flags: JSON_THROW_ON_ERROR);
            ensure($manifest->name === $name && $manifest->version === $version, 'Wrong Composer manifest');
        } finally {
            $zip->close();
        }
        checkSourceZip($path);
    }
}

function rcExtract(string $path, string $folder, object $receipt): string
{
    $budget = new RcStream();
    $item = $receipt->artifact;
    ensure(!is_link($path) && $item->size_in_bytes === filesize($path) && $item->digest === 'sha256:' . $budget->digest($path),
        'GitHub artifact size or SHA-256 differs');
    $data = "$folder/data";
    rcUnpack($path, $data, RC_JOBS[$item->name][2], $budget);
    $receipt->files = (object) rcInventory($data, $budget);
    return $data;
}

function rcVerifyArtifact(string $folder, string $name, string $sha, string $hash, ?string $tree = null, ?int $run = null): object
{
    return verifyBuildArtifact($folder, $name, $sha, $hash, $tree, $run, false);
}

function integrationVerifyArtifact(string $folder, string $name, string $sha, string $hash, string $tree, int $run): object
{
    return verifyBuildArtifact($folder, $name, $sha, $hash, $tree, $run, true);
}

function verifyBuildArtifact(string $folder, string $name, string $sha, string $hash, ?string $tree, ?int $run, bool $integration): object
{
    $path = "$folder/receipt.json";
    ensure(!is_link($folder) && !is_link($path) && is_file($path), 'Linked or missing artifact receipt');
    $raw = file_get_contents($path);
    ensure(hash('sha256', $raw) === $hash, 'Different artifact receipt');
    $receipt = json_decode($raw, flags: JSON_THROW_ON_ERROR);
    $pins = readJson(__DIR__ . '/component-versions.json');
    $plugins = array_keys((array) $pins->plugins);
    if ($integration) {
        ensure($tree !== null && $run !== null && $receipt->version === validateIntegration($receipt->branch, $sha, $pins, $plugins)
            && $receipt->channel === 'integration' && $receipt->sdk === $pins->sdk && $receipt->distributable === false,
            'Wrong integration receipt');
    } else {
        ensure($receipt->version === validateCandidate($receipt->branch, $pins, $plugins)
            && !property_exists($receipt, 'channel') && !property_exists($receipt, 'distributable'), 'Wrong release receipt');
    }
    $job = $receipt->job;
    ensure($receipt->schema === 2 && $receipt->repository === RC_REPO && $receipt->repository_id === RC_REPO_ID
        && $receipt->workflow === RC_WORKFLOW && $receipt->sha === $sha && $receipt->artifact->name === $name
        && $job->name === RC_JOBS[$name][0] && $job->conclusion === 'success'
        && $job->runner_group_name === 'GitHub Actions' && $job->labels === [RC_JOBS[$name][1]]
        && preg_match('/^[0-9a-f]{64}$/D', $job->logSha256) && $job->run_attempt > 0
        && ($tree === null || $receipt->tree === $tree) && ($run === null || $receipt->run === $run), 'Wrong artifact receipt');
    $expected = (array) $receipt->files;
    ksort($expected);
    ensure(rcInventory("$folder/data", new RcStream()) === $expected, 'Artifact changed after download');
    return $receipt;
}

function rcApi(string $endpoint, ?string $path = null, int $limit = 33554432): string
{
    $cmd = ['timeout', '--kill-after=5', '1200', 'gh', 'api', '--hostname', 'github.com', '--allow-escape-sequences',
        'repos/' . RC_REPO . "/actions/$endpoint"];
    $out = $path === null ? null : fopen($path, 'xb');
    $proc = proc_open($cmd, [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $pipes);
    $budget = new RcStream();
    $result = '';
    try {
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 65536);
            ensure($chunk !== false && ($chunk !== '' || feof($pipes[1])), 'Failed to read GitHub response');
            $limit -= strlen($chunk);
            ensure($limit >= 0, 'Excess GitHub response data');
            $budget->pace(strlen($chunk));
            if ($out !== null) {
                ensure(fwrite($out, $chunk) === strlen($chunk), 'Short download write');
            } else {
                $result .= $chunk;
            }
        }
    } finally {
        fclose($pipes[1]);
        if ($out !== null) {
            fclose($out);
        }
        $code = proc_close($proc);
    }
    ensure($code === 0, 'GitHub request failed');
    return $result;
}

function rcGet(string $endpoint): object
{
    return json_decode(rcApi($endpoint), flags: JSON_THROW_ON_ERROR);
}

function rcList(object $result, string $field): array
{
    ensure($result->total_count === count($result->$field), "Incomplete $field inventory");
    return $result->$field;
}

function rcProvenance(int $run, string $sha, string $name, object $pins): object
{
    $endpoint = "runs/$run";
    $receipt = rcMetadata($run, $sha, $name, rcGet($endpoint),
        rcList(rcGet("$endpoint/jobs?filter=latest&per_page=100"), 'jobs'),
        rcList(rcGet("$endpoint/artifacts?per_page=100"), 'artifacts'), $pins);
    $receipt->job->logSha256 = rcVerifyUpload($receipt, rcApi("jobs/{$receipt->job->id}/logs"));
    return $receipt;
}

function rcNumber(string $arg): int
{
    ensure((string) (int) $arg === $arg && (int) $arg > 0, 'Expected a positive numeric ID');
    return (int) $arg;
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    [$id, $sha, $name, $output] = array_splice($argv, 1, 4);
    $args = options(['scratch', 'source']);
    ensure(!isset($args[0]) && isset(RC_JOBS[$name]) && !is_link($output) && !file_exists($output)
        && preg_match('/^[a-f0-9]{40}$/D', $sha), 'Supply run, commit SHA, artifact and fresh directory');
    $pins = readJson(__DIR__ . '/component-versions.json');
    $receipt = rcProvenance(rcNumber($id), $sha, $name, $pins);
    if (isset($args['source'])) {
        $tree = trim(output(['git', '--no-replace-objects', 'rev-parse', '--verify', "$sha^{tree}"], $args['source']));
        ensure($tree === $receipt->tree, 'Different local Git tree');
    }
    directory(dirname($output));
    $folder = temporary(dirname($output), '.artifact-');
    try {
        $scratch = temporary($args['scratch'] ?? dirname($output), '.download-');
        $path = "$scratch/artifact.zip";
        try {
            rcApi("artifacts/{$receipt->artifact->id}/zip", $path, $receipt->artifact->size_in_bytes);
            $data = rcExtract($path, $folder, $receipt);
        } finally {
            removeTree($scratch);
        }
        if ($name === 'rc-catalog') {
            rcValidateCatalog($data, $pins);
        }
        writeJson("$folder/receipt.json", $receipt);
        $hash = hash_file('sha256', "$folder/receipt.json");
        ensure(!file_exists($output) && !is_link($output) && rename($folder, $output), 'Occupied artifact path');
        echo "$sha $name {$receipt->artifact->digest} ", count((array) $receipt->files), " files\nReceipt SHA-256: $hash\n";
    } finally {
        if (is_dir($folder)) {
            removeTree($folder);
        }
    }
}
