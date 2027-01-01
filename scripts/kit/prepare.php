<?php

declare(strict_types=1);

require_once __DIR__ . '/../verify-runs.php';
require_once __DIR__ . '/../verify-rebuild.php';
require_once __DIR__ . '/../verify-profiles.php';

// A rehearsal only consumes kits whose original ZIPs were independently
// replayed without networking, including on a partial workflow rerun.
function rehearsalOrigin(HostedBuild $build, string $platform, Closure $log): object
{
    ensure(isset(RC_TARGETS[$platform]), 'Unexpected kit platform');
    $run = $build->run('observer');
    $all = $build->latest('observer');
    $skipped = ['native', 'public-kit', 'rehearse', 'confirm'];
    $suites = ['runs', 'plugins', 'sources', 'apple', ...array_keys(RC_TARGETS)];
    ensure(count($all) === count($suites) + count($skipped), 'Wrong observer workflow');
    foreach ($skipped as $name) {
        $row = rcOne($all, $name);
        ensure($row->run_id === $run->id && $row->head_sha === $build->source->sha && $row->conclusion === 'skipped',
            'Unexpected observer mode');
    }
    $jobs = [];
    foreach ($suites as $suite) {
        $steps = ['Check the public checkout and verifier fixtures', 'Verify original executions, uploads and observations'];
        if (isset(RC_TARGETS[$suite])) {
            $steps[] = 'Rebuild from original ZIPs without network access or credentials';
        }
        $jobs[$suite] = $build->job('observer', "verify ($suite)", 'ubuntu-24.04', $steps);
    }
    ensure(count(array_unique(array_column($jobs, 'id'))) === count($suites), 'Reused observer execution');
    $job = $jobs[$platform];
    $item = $build->upload('observer', $job, "verified-$platform-{$build->source->sha}-$job->run_attempt");
    $proof = (object) ['run' => $run->id, 'artifact' => rcFields($item, ['id', 'name', 'digest', 'size_in_bytes']),
        'job' => rcFields($job, ['id', 'run_attempt', 'runner_id', 'started_at', 'completed_at'])];
    $bytes = $log($job->id);
    $text = str_replace("\r\n", "\n", $bytes);
    // The Windows GitHub CLI can return CRLF. Compare the same log on Linux.
    $proof->job->logSha256 = rcVerifyUpload($proof, $text);
    ensure(preg_match_all('~^\S+Z Observer inputs SHA-256: ([a-f0-9]{64})$~m', $text, $inputs) === 1
        && $inputs[1][0] === $build->inputDigest(), 'Different observer inputs');
    ensure(preg_match_all("~^\\S+Z PASS $platform ([a-f0-9]{64})$~m", $text, $match) === 1
        && preg_match_all("~^\\S+Z PASS replay $platform: ([a-f0-9]{64}), identical archive, checksums and report$~m",
            $text, $replay) === 1 && $match[1][0] === $replay[1][0],
        'Missing matching offline replay');
    $proof->inputs = $inputs[1][0];
    $proof->report = $match[1][0];
    return $proof;
}

function rehearsalReport(object $receipt, HostedBuild $build, string $platform): string
{
    $source = $build->source;
    $result = $receipt->result;
    $base = "SurfacePHP-$source->version-$platform";
    ensure(rcExactMap($receipt->source, (array) $source) && $receipt->suite === $platform && $result->run === $build->pins->sdk
        && rcExactMap($result->source, (array) $source) && $result->target === $platform && $result->catalog === $build->pins->catalog
        && $result->guideBuilder === hash('sha256', str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../rc-guides.php')))
        && is_int($result->guideLinks) && $result->guideLinks >= 50 && $result->archive->name === "$base.zip"
        && rcHash($result->archive->sha256) && rcHash($result->sdk) && is_int($result->archive->bytes)
        && $result->archive->bytes > 0 && $result->archive->bytes <= RC_LIMIT
        && $result->archive->files === count((array) $result->files) + 1
        && hash('sha256', rcKitSums((array) $result->files)) === $result->archive->checksums
        && $result->files->{"surface-sdk-$platform.zip"} === $result->sdk
        && $result->files->{'catalog/catalog.json'} === $result->catalog
        && property_exists($result->files, 'INTEGRATION-ONLY.txt') === $build->integration,
        'Different kit, catalog or channel');
    return $base;
}

function rehearseKit(HostedBuild $build, object $origin, string $platform, string $dir): string
{
    $rate = new RcStream();
    $delivery = "$dir/delivery.zip";
    $item = $origin->artifact;
    ensure(filesize($delivery) === $item->size_in_bytes && 'sha256:' . $rate->digest($delivery) === $item->digest,
        'Different Actions ZIP');
    $verified = "$dir/verified";
    rcUnpack($delivery, $verified, null, new RcStream(1));
    $report = "$verified/$platform.json";
    ensure($rate->digest($report) === $origin->report, 'Different kit report');
    $receipt = readJson($report);
    $base = rehearsalReport($receipt, $build, $platform);
    $result = $receipt->result;
    $archive = $result->archive;
    $kit = "$verified/$base.zip";
    $inputs = kitInputNames($platform);
    $inventory = ["$base.zip", "$platform.json", "$platform.sha256", ...array_map(fn($key) => "$key-receipt.json", $inputs)];
    if ($platform === 'linux-x64') {
        $inventory[] = 'profiles.json';
        $profiles = readJson("$verified/profiles.json");
        ensure(rcExactMap($profiles->source, (array) $build->source) && $profiles->result->sdk === $result->sdk
            && rcExactMap($profiles->result->totals, ['PASS' => 216, 'N/A' => 4])
            && count((array) $profiles->result->results) === 10
            && !array_diff(array_keys(PUBLIC_SUITES), array_keys((array) $profiles->result->results))
            && array_all((array) $profiles->result->results, fn($row) => $row->proof->run === $build->pins->profiles),
            'Different installed SDK observations');
    }
    $actual = array_diff(scandir($verified), ['.', '..']);
    sort($actual, SORT_STRING);
    sort($inventory, SORT_STRING);
    ensure($actual === $inventory, 'Unexpected observer files');
    ensure(count((array) $result->origins) === count($inputs), 'Wrong receipt list');
    foreach ($inputs as $name) {
        $input = $result->origins->$name;
        $path = "$verified/$name-receipt.json";
        ensure($rate->digest($path) === $input->receipt, "Different receipt: $name");
        $proof = readJson($path);
        ensure($proof->job == $input->job && $proof->artifact == $input->artifact && $proof->artifact->name === $name
            && $proof->sha === $build->source->sha && $proof->tree === $build->source->tree
            && $proof->run === $build->pins->sdk && $proof->version === $build->source->version, "Different producer: $name");
    }
    ensure(filesize($kit) === $archive->bytes && $rate->digest($kit) === $archive->sha256
        && $rate->digest("$verified/$platform.sha256") === $archive->checksums, 'Changed kit or replay checksums');
    rcUnpack($kit, "$dir/clean", null, new RcStream(1));
    $root = "$dir/clean/$base";
    ensure(scandir("$dir/clean") === ['.', '..', $base], 'Unexpected kit layout');
    $expected = (array) $result->files + ['SHA256SUMS' => $archive->checksums];
    $entries = [];
    foreach (filesIn($root) as $key => $path) {
        ensure(isset($expected[$key]) && $rate->digest($path) === $expected[$key], "Unlisted or changed file: $key");
        $entries[$key] = $path;
        unset($expected[$key]);
    }
    $pins = readJson("$root/versions.json");
    $version = $build->source->sdk ?? $build->source->version;
    $components = readJson(__DIR__ . '/../component-versions.json');
    ensure(!$expected && rcGuideLinks($entries) === $result->guideLinks && $pins->sdk === $version
        && rcExactMap($pins->source, (array) $build->source + ['run' => $build->pins->sdk])
        && $pins->channel === ($build->integration ? 'integration' : ($version === '1.0.0' ? 'stable' : 'prerelease'))
        && array_keys((array) $pins->platforms) === [$platform]
        && rcExactMap($pins->platforms->$platform, ['sha256' => $result->sdk, 'url' => "surface-sdk-$platform.zip"])
        && $pins->catalogSha256 === $result->catalog && $pins->target === '1.0.0' && $pins->abi === 1
        && $pins->studioBase === trim(file_get_contents(__DIR__ . '/../studio-revision'))
        && array_all((array) $components, fn($value, $key) => $key === 'plugins'
            ? rcExactMap($pins->plugins, (array) $value) : $pins->$key === $value), 'Incomplete kit');
    if ($build->integration) {
        ensure(file_get_contents("$root/INTEGRATION-ONLY.txt")
            === "Test build {$build->source->sha}. Do not distribute or use for updates.\n", 'Wrong integration marker');
    }
    writeJson("$dir/input.json", compact('platform', 'origin', 'version', 'archive') + [
        'source' => $build->source, 'sdk' => $result->sdk, 'catalog' => $result->catalog,
    ]);
    echo "Verified clean kit $base: $archive->files files, SHA-256 $archive->sha256\n";
    return "KIT_NAME=$base\nKIT_VERSION=$version\nKIT_CATALOG=$result->catalog\n";
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
$platform = match (PHP_OS_FAMILY) {
    'Windows' => 'windows-x64', 'Darwin' => 'macos-arm64', 'Linux' => 'linux-x64',
};
ensure(getenv('GITHUB_ACTIONS') === 'true' && getenv('GITHUB_REPOSITORY') === RC_REPO
    && getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('RUNNER_TEMP') && getenv('GH_TOKEN')
    && getenv('GITHUB_ENV') && $argc === 2 && $argv[1] === $platform, 'Use a matching disposable GitHub runner');
$source = verifiedBuildSource(ROOT, getenv('GITHUB_SHA'), getenv('GITHUB_REF_NAME') === 'ci/v1-integration');
ensure($source->branch === getenv('GITHUB_REF_NAME'), 'Unexpected source branch');
$api = 'repos/' . RC_REPO . '/actions';
$query = static fn(string $path) => output(['gh', 'api', '--hostname', 'github.com', '--allow-escape-sequences', "$api/$path"]);
$build = new HostedBuild($source, json_decode(getenv('BUILD_RUNS'), flags: JSON_THROW_ON_ERROR),
    static fn($path) => json_decode($query($path), flags: JSON_THROW_ON_ERROR), rcNumber(getenv('KIT_RUN')));
$origin = rehearsalOrigin($build, $platform, static fn($id) => $query("jobs/$id/logs"));
$item = $origin->artifact;
$dir = getenv('RUNNER_TEMP') . '/rehearsal';
ensure(!is_link($dir) && !file_exists($dir) && mkdir($dir, 0700), 'Use a fresh temporary directory');
// curl is available on all three systems. Keep authentication off its command
// line and remove the token before extracting any bytes or running tests.
$token = getenv('GH_TOKEN');
putenv('GH_TOKEN');
$curl = proc_open(['curl', '-fsSL', '--proto', '=https', '--proto-redir', '=https', '--limit-rate', (new RcStream())->mib . 'M',
    '--retry', '3', '--max-filesize', (string) $item->size_in_bytes, '-H', '@-', '-o', "$dir/delivery.zip",
    "https://api.github.com/$api/artifacts/$item->id/zip"], [['pipe', 'r'], STDOUT, STDERR], $pipes);
fwrite($pipes[0], "Authorization: Bearer $token\n");
fclose($pipes[0]);
unset($token);
ensure(proc_close($curl) === 0, 'Cannot retrieve verified kit');
$env = rehearseKit($build, $origin, $platform, $dir);
ensure(file_put_contents(getenv('GITHUB_ENV'), $env, FILE_APPEND) === strlen($env), 'Cannot pass kit name');
