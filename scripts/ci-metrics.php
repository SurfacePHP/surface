<?php

declare(strict_types=1);

// Isolated experiment. Both invocations use the very same UI, timer and
// comparison code. A sample starts a fresh process, with normal disk caches.
require_once __DIR__ . '/rc-artifacts.php';
require_once ROOT . '/tests/compare-linux-metrics.php';

const LINUX_INPUTS = [
    'before' => [
        52613453353, '7068930e4a00845854f5fa986cafa22b4b4514af', 'bf83cde4d2605a7099356a594d2c713c250cd914',
        162822032657, 18185907577, '36da441b48671d458997f8867551962fd7be9255cbed570300a834c0f376d35d',
        '5727e7f5d062e8556dbbcf81ed115a118ff8a3bfe963d2c0fd7c57ce6eb4bf27',
    ],
    'after' => [
        52787942700, 'f92ee338e8303392b08cece3ef944103c6f9e41d', '6c7ea12171149a7a70b7e02041a053ce6fc8cb53',
        163439904732, 18262846934, 'fbbc2efaf96edf61312289edd71c1294324b9bc63246c33fa3b560f5d3a25ae0',
    ],
];
const LINUX_SERIES = ['before', 'after', 'after', 'before', 'after', 'before', 'before', 'after'];
const LINUX_SAMPLES = 5;

function measurementSources(): array
{
    $files = [
        'installer/install.sh', 'templates/app.php', 'tests/linux-metrics.php', 'tests/compare-linux-metrics.php',
        'tests/display.php', 'tests/process.php', 'tests/ocr.php', 'tests/x11/src/main.rs', 'tests/x11/Cargo.lock',
        'tests/x11/Cargo.toml', 'tests/loopback-only.sh', 'scripts/ci-metrics.sh', 'scripts/ci-metrics.php',
    ];
    return array_combine($files, array_map(fn($name) => hash_file('sha256', ROOT . "/$name"), $files));
}

function releaseDigest(ZipArchive $zip, string $group, string $sha): string
{
    $read = static function (string $name) use ($zip): string {
        $stat = $zip->statName("release/$name");
        ensure($stat && $stat['size'] > 0 && $stat['size'] < 2048, "Unexpected $name size");
        return $zip->getFromIndex($stat['index']);
    };
    ensure(preg_match('/^1\.0\.0-rc\.6 ([0-9a-f]{64})\n$/D', $read('install-linux-x64.txt'), $match) === 1,
        'Invalid offline manifest');
    $sdk = $match[1];
    $index = ['schema' => 1, 'releases' => [['version' => '1.0.0-rc.6', 'artifacts' => [
        'linux-x64' => ['url' => 'surface-sdk-linux-x64.zip', 'sha256' => $sdk],
    ]]]];
    if ($group === 'after') {
        $index['integration'] = $sha;
    } else {
        ensure($group === 'before' && $sdk === LINUX_INPUTS['before'][6], 'Different baseline SDK');
    }
    ensure(json_decode($read('release-index.json'), true, flags: JSON_THROW_ON_ERROR) == $index, 'Wrong SDK channel or checksum');
    return $sdk;
}

function measuredProducer(string $group, string $base): object
{
    [$run, $sha, $tree, $jobId, $artifactId, $digest] = LINUX_INPUTS[$group];
    $job = rcGet("jobs/$jobId");
    $item = rcGet("artifacts/$artifactId");
    $workflow = rcGet("runs/$run/attempts/$job->run_attempt");
    $receipt = buildMetadata($run, $sha, 'linux-sdk', $workflow, [$job], [$item],
        readJson(__DIR__ . '/component-versions.json'), $group === 'after');
    ensure($receipt->tree === $tree && $job->id === $jobId && $item->id === $artifactId && $job->runner_id > 0
        && $item->digest === "sha256:$digest" && $job->run_attempt === $workflow->run_attempt,
        "Wrong archived Linux producer: $group");
    $receipt->job->logSha256 = rcVerifyUpload($receipt, rcApi("jobs/$jobId/logs", limit: 128 << 20));
    $dir = "$base/$group";
    directory($dir);
    $path = "$dir/github.zip";
    rcApi("artifacts/$artifactId/zip", $path, $item->size_in_bytes);
    ensure(filesize($path) === $item->size_in_bytes && hash_file('sha256', $path) === $digest, 'Different downloaded ZIP');
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Unreadable archive');
    $sdk = releaseDigest($zip, $group, $sha);
    $required = ['release/install.sh' => hash_file('sha256', ROOT . '/installer/install.sh'),
        'release/install-linux-x64.txt' => hash('sha256', "1.0.0-rc.6 $sdk\n"), 'release/surface-sdk-linux-x64.zip' => $sdk];
    $found = [];
    foreach (rcZipMembers($zip) as $name => [$index, , $bytes, $folder]) {
        if (!isset($required[$name])) continue;
        ensure(!$folder && $bytes > 0 && $bytes < (512 << 20), 'Unexpected release file');
        $handle = $zip->getStreamIndex($index);
        $target = "$dir/$name";
        directory(dirname($target));
        $out = fopen($target, 'xb');
        ensure(stream_copy_to_stream($handle, $out) === $bytes && fclose($out) && fclose($handle)
            && hash_file('sha256', $target) === $required[$name], "Unexpected $group $name");
        $found[$name] = true;
    }
    ensure($zip->close() && count($found) === count($required), 'Incomplete archive');
    $receipt->files = (object) $required;
    echo "$group: job $jobId, Actions artifact $artifactId $digest, SDK $sdk\n";
    return $receipt;
}

function sampleImages(string $dir, bool $review): array
{
    // TestDisplay::point leaves the last pre-click image alongside the
    // 22 state checks. Keep and validate it without counting another launch.
    $wanted = ['before' => '/Count:\s*0\b/', 'after' => '/Count:\s*1\b/', 'action' => '/Count:\s*0\b/'];
    foreach (['first', 'second', 'third', 'fourth', 'fifth'] as $index => $word) {
        $wanted["reloaded-$index"] = "/Reloaded\\s+$word\\b/";
        $wanted["preserved-$index"] = '/Count:\s*1\b/';
        $wanted["launch-$index"] = '/Count:\s*0\b/';
        $wanted["increment-$index"] = '/Count:\s*1\b/';
    }
    $shots = [];
    ensure(count(glob("$dir/*.png")) === count($wanted), 'Missing or extra test frames');
    foreach ($wanted as $name => $pattern) {
        $path = "$dir/$name.png";
        [$width, $height, $type] = getimagesize($path);
        ensure($type === IMAGETYPE_PNG && $width >= 308 && $height >= 79 && $width <= 1024 && $height <= 768,
            "Invalid window: $name");
        $shots[$name] = hash_file('sha256', $path);
        if ($review) {
            $crop = "$dir/ocr.pgm";
            run(['convert', $path, '-crop', '300x75+8+4', '+repage', '-resize', '300%', '-negate', $crop]);
            $text = output(['tesseract', $crop, 'stdout', '--psm', '6']);
            unlink($crop);
            ensure(preg_match($pattern, $text) === 1, "Unexpected counter in $name");
        }
    }
    return $shots;
}

function combineSamples(array $blocks): object
{
    ensure(count($blocks) === 4, 'Incomplete blocks');
    $result = clone $blocks[0];
    $result->samples = [];
    $result->editToPhpMs = [];
    $origins = [];
    foreach ($blocks as $block) {
        compareLinuxMetrics($blocks[0], $block);
        foreach (['sdk', 'standalone', 'watcher', 'watchHelper', 'sdkRuntimeBytes', 'webBundleBytes', 'bundleBytes'] as $key) {
            ensure($block->$key === $result->$key, "Changed binary or size within one group: $key");
        }
        array_push($result->samples, ...$block->samples);
        array_push($result->editToPhpMs, ...$block->editToPhpMs);
        $origins[] = $block->sha256;
    }
    $result->median = new stdClass();
    foreach (SAMPLE_FIELDS as $key) {
        $values = $key === 'editToPhpMs' ? $result->editToPhpMs : array_column($result->samples, $key);
        ensure(count($values) === 20, 'Unexpected aggregate size');
        sort($values, SORT_NUMERIC);
        $result->median->$key = ($values[9] + $values[10]) / 2;
    }
    $result->sha256 = hash('sha256', testReportJson($origins));
    return $result;
}

function judgeSamples(string $base, bool $review): array
{
    $output = "$base/results";
    $input = "$output/producers.json";
    $producers = readJson($input);
    $result = ['producers' => hash_file('sha256', $input), 'sources' => measurementSources(),
        'order' => LINUX_SERIES, 'samplesPerBlock' => LINUX_SAMPLES,
        'method' => 'New process with warm disk caches to X11 map; edit to PHP marker; OCR outside timing; idle CPU as percent of one core.'];
    $samples = [];
    foreach (LINUX_INPUTS as $group => [$run, $sha, $tree, $job, $upload, $zip]) {
        $producer = $producers->$group;
        $release = $producer->files->{'release/surface-sdk-linux-x64.zip'};
        ensure($producer->sha === $sha && $producer->run === $run && $producer->tree === $tree
            && $producer->job->id === $job && $producer->artifact->id === $upload && $producer->artifact->digest === "sha256:$zip"
            && hash_file('sha256', "$base/$group/release/surface-sdk-linux-x64.zip") === $release
            && file_get_contents("$base/$group/release/install-linux-x64.txt") === "1.0.0-rc.6 $release\n"
            && ($group === 'before' ? $release === LINUX_INPUTS['before'][6] : $release !== LINUX_INPUTS['before'][6]),
            'Wrong SDK identity');
    }
    foreach (LINUX_SERIES as $block => $group) {
        $dir = "$output/$block-$group";
        $sdk = "$base/$group/Surface SDK Ω";
        $data = linuxMetrics("$dir/metrics.json");
        ensure(count($data->samples) === LINUX_SAMPLES && $data->version === 'SurfacePHP 1.0.0-rc.6'
            && $data->display === 'Xvfb' && $data->idleSeconds === 5 && $data->clockHz > 0 && $data->limits === null
            && $data->template === hash_file('sha256', ROOT . '/templates/app.php')
            && $data->sdk === hash_file('sha256', "$sdk/surface.bin")
            && $data->watcher === hash_file('sha256', "$sdk/watch-project.php")
            && $data->watchHelper === hash_file('sha256', "$sdk/surface-watch")
            && $data->script === hash_file('sha256', ROOT . '/tests/linux-metrics.php')
            && $data->displayScript === hash_file('sha256', ROOT . '/tests/display.php')
            && array_keys((array) $data->runtimeBytes) === ['surface.bin', 'surface-native.bin', 'surface-core.bin',
                'surface-web.bin', 'php.bin', 'lib/libphp.so']
            && $data->webIncludesEmbed === false && count(array_filter($data->editToPhpMs, fn($ms) => $ms > 0)) === LINUX_SAMPLES
            && array_all($data->samples,
                fn($s) => $s->windowMappedMs > 0 && $s->rssKiB >= $s->pssKiB && $s->pssKiB > 0 && $s->threads >= 1),
            "Missing or different inputs in block $block");
        foreach ($data->runtimeBytes as $name => $size) {
            ensure(filesize("$sdk/" . rcPath($name)) === $size && $size > 0, 'Different runtime size');
        }
        $samples[$group][] = $data;
        $result['blocks'][] = ['group' => $group, 'metrics' => $data->sha256, 'screens' => sampleImages($dir, $review)];
    }
    foreach (range(0, 3) as $pair) {
        $result['pairs'][] = compareLinuxMetrics($samples['before'][$pair], $samples['after'][$pair]);
    }
    $result['comparison'] = compareLinuxMetrics(combineSamples($samples['before']), combineSamples($samples['after']));
    return $result;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
umask(0077);
ensure($argc === 2 && PHP_OS_FAMILY === 'Linux' && posix_getuid() > 0, 'Use the disposable Linux runner');
$base = getenv('RUNNER_TEMP') . '/metrics';
$output = "$base/results";
$summary = "$output/comparison.json";
if ($argv[1] === 'measure') {
    ensure(!getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN') && getenv('SURFACE_TEST_LOOPBACK_NS') === readlink('/proc/self/ns/net')
        && trim(output(['ip', 'route'])) === '' && getenv('HOME') === "$base/home", 'Expected an isolated test environment');
    foreach (LINUX_SERIES as $block => $group) {
        echo "Block $block $group\n";
        $env = ['SURFACE_SDK' => "$base/$group/Surface SDK Ω/surface"] + getenv();
        echo output([PHP_BINARY, 'tests/linux-metrics.php', "$output/$block-$group", (string) LINUX_SAMPLES], ROOT, $env);
        $log = file_get_contents("$output/$block-$group/app.log");
        ensure(substr_count($log, 'Source changed; reloading application...') === LINUX_SAMPLES, 'Unexpected number of reloads');
    }
    testReport($summary, judgeSamples($base, false));
    echo 'Isolated comparison SHA-256: ', hash_file('sha256', $summary), "\n";
    return;
}
ensure(getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_REPOSITORY') === RC_REPO
    && getenv('GITHUB_REF_NAME') === 'ci/v1-metrics', 'Use the benchmark workflow');
if ($argv[1] === 'prepare') {
    ensure(!file_exists($base) && !is_link($base), 'Occupied input path');
    directory($output);
    foreach (array_keys(LINUX_INPUTS) as $group) {
        $producers[$group] = measuredProducer($group, $base);
    }
    testReport("$output/producers.json", $producers);
    return;
}
ensure($argv[1] === 'review' && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN'), 'Expected a separate review');
$result = judgeSamples($base, true);
ensure(file_get_contents($summary) === testReportJson($result), 'Changed benchmark or inputs');
foreach ($result['comparison']['metrics'] as $name => $metric) {
    echo "$name: ", json_encode($metric, JSON_THROW_ON_ERROR), "\n";
}
echo "PASS 20 launches and 20 reloads per SDK, 176 state frames and 8 pre-click frames: ", hash_file('sha256', $summary), "\n";
