<?php

declare(strict_types=1);

require_once getcwd() . '/scripts/rc-artifacts.php';

const CANDIDATE = '7068930e4a00845854f5fa986cafa22b4b4514af';
const CATALOG = 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa';

umask(0077);
[, $platform] = $argv;
$pins = readJson(__DIR__ . '/rc6-deliveries.json');
ensure(in_array($platform, ['windows-x64', 'linux-x64', 'macos-arm64'], true) && isset($pins->$platform),
    'Review and pin this kit before rehearsal');
$pin = $pins->$platform;
[$id, $revision, $jobId] = [$pin->run, $pin->revision, $pin->job];
ensure(getenv('GITHUB_REPOSITORY') === RC_REPO && getenv('RUNNER_ENVIRONMENT') === 'github-hosted',
    'Use a disposable hosted runner');
$tmp = getenv('RUNNER_TEMP');
$fresh = "$tmp/rehearsal";
ensure(!file_exists($fresh) && !is_link($fresh), 'Choose a fresh directory');
directory($fresh);
$api = 'repos/' . RC_REPO . '/actions';
$query = static fn(string $path) => output(['gh', 'api', '--allow-escape-sequences', "$api/$path"]);
$get = static fn(string $path) => json_decode($query($path), flags: JSON_THROW_ON_ERROR);
$run = $get("runs/$id");
rcRepository($run);
ensure($run->head_sha === $revision && $run->head_branch === 'ci/verify-rc6' && $run->id === $id
    && $run->workflow_id === 473544598 && $run->event === 'push' && $run->path === '.github/workflows/verify-rc6.yml',
    'Different kit producer');
$job = $get("jobs/$jobId");
ensure($job->run_id === $id && $job->head_sha === $revision && $job->name === "verify ($platform)"
    && $job->conclusion === 'success' && $job->run_attempt === 1 && $job->runner_group_id === 0
    && $job->labels === ['ubuntu-24.04'] && $job->runner_id > 0, 'Unconfirmed kit job');
$item = rcOne(rcList($get("runs/$id/artifacts?per_page=100"), 'artifacts'), "verified-$platform-" . CANDIDATE);
ensure($item->id === $pin->artifact && $item->digest === "sha256:$pin->digest", 'Different delivery');
ensure($item->workflow_run->head_sha === $revision && $item->workflow_run->id === $id
    && $item->workflow_run->repository_id === RC_REPO_ID && $item->workflow_run->head_repository_id === RC_REPO_ID
    && !$item->expired && $item->size_in_bytes > 0 && $item->size_in_bytes < RC_LIMIT
    && rcTimestamp($item->created_at) >= rcTimestamp($job->started_at)
    && rcTimestamp($item->created_at) <= rcTimestamp($job->completed_at), 'Wrong kit origin');
$log = $query("jobs/$jobId/logs");
$logHash = rcVerifyUpload((object) ['run' => $id, 'artifact' => $item], $log);
$delivery = "$fresh/delivery.zip";
// Pass the token only to the download process, never to a test.
$curl = proc_open(['curl', '-fsSL', '--proto', '=https', '--proto-redir', '=https', '--limit-rate', '3M',
    '--retry', '3', '--max-filesize', (string) $item->size_in_bytes, '-H', '@-', '-o', $delivery,
    "https://api.github.com/$api/artifacts/$item->id/zip"], [['pipe', 'r'], STDOUT, STDERR], $pipes);
fwrite($pipes[0], 'Authorization: Bearer ' . getenv('GH_TOKEN') . "\n");
fclose($pipes[0]);
ensure(proc_close($curl) === 0, 'Download failed');
$rate = new RcStream();
ensure(filesize($delivery) === $item->size_in_bytes && 'sha256:' . $rate->digest($delivery) === $item->digest,
    'Wrong artifact bytes');
rcUnpack($delivery, "$fresh/verified", null, new RcStream(1));
$report = "$fresh/verified/$platform.json";
$digest = $rate->digest($report);
ensure($digest === $pin->report && substr_count(str_replace("\r\n", "\n", $log), " PASS $platform $digest\n") === 1,
    'Different kit report');
$receipt = readJson($report);
$result = $receipt->result;
$archive = $result->archive;
$base = "SurfacePHP-1.0.0-rc.6-$platform";
$kit = "$fresh/verified/$base.zip";
ensure($receipt->source->sha === CANDIDATE && $receipt->suite === $platform && $result->run === 52613453353
    && $result->source == $receipt->source && $result->target === $platform && $result->catalog === CATALOG
    && $result->guideBuilder === hash_file('sha256', __DIR__ . '/rc6-guides.php') && $result->guideLinks >= 50
    && $archive->name === "$base.zip" && $archive->sha256 === $pin->archive && $archive->checksums === $pin->checksums
    && filesize($kit) === $archive->bytes
    && $rate->digest($kit) === $archive->sha256,
    'Different kit or candidate');
rcUnpack($kit, "$fresh/clean", null, new RcStream(1));
$root = "$fresh/clean/$base";
$expected = (array) $result->files + ['SHA256SUMS' => $archive->checksums];
ensure($expected['examples/nsh-shortcut/app.php'] === $expected['examples/nsh-shortcut.php']
    && $expected['examples/nsh-shortcut.php'] === hash_file('sha256', ROOT . '/examples/nsh-shortcut.php'),
    'Different shortcut project');
ensure(count($expected) === $archive->files && scandir("$fresh/clean") === ['.', '..', $base], 'Unexpected kit layout');
$entries = [];
foreach (filesIn($root) as $key => $path) {
    ensure(isset($expected[$key]) && $rate->digest($path) === $expected[$key], "Unlisted or changed file: $key");
    $entries[$key] = $path;
    unset($expected[$key]);
}
require_once __DIR__ . '/rc6-guides.php';
ensure(rcGuideLinks($entries) === $result->guideLinks, 'Changed links in extracted documentation');
$pins = readJson("$root/versions.json");
ensure(!$expected && $pins->sdk === '1.0.0-rc.6' && $pins->source->sha === CANDIDATE
    && $pins->platforms->$platform->sha256 === $result->sdk && $pins->catalogSha256 === CATALOG
    && count((array) $pins->plugins) === 84, 'Incomplete kit');
$origin = rcFields($item, ['id', 'digest', 'size_in_bytes']);
writeJson("$fresh/input.json", compact('platform', 'id', 'revision', 'jobId', 'logHash', 'origin', 'digest', 'archive'));
echo "Verified clean kit $base: $archive->files files, SHA-256 $archive->sha256\n";
