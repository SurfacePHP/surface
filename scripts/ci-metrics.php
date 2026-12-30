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
        52805241996, 'f45984d0338d9f97a2c7184975a2f5457a9ebc55', '0f34623c2b5852a63914c3f04adb3546fda494a7',
        163466582004, 18265911251, '5c52156c825167a968bbbfe4fcf4679aea6b5391a9389607154d11ce16440f19',
        'b04a22c450522534d5dee37dad7a386b2280533ddb8b76b42cb2f2c794916116',
    ],
];
const LINUX_SERIES = ['before', 'after', 'after', 'before', 'after', 'before', 'before', 'after'];
const LINUX_SAMPLES = 5;
// The default project ID comes from the temporary path. The CLI adds
// "app" if the hash starts with a digit, changing the exported byte count.
const LINUX_APP_ID = 'dev.surfacephp.benchmark';

function measurementSources(): array
{
    $files = [
        'installer/install.sh', 'templates/app.php', 'tests/linux-metrics.php', 'tests/compare-linux-metrics.php',
        'tests/display.php', 'tests/process.php', 'tests/ocr.php', 'tests/x11/src/main.rs', 'tests/x11/Cargo.lock',
        'tests/x11/Cargo.toml', 'tests/loopback-only.sh', 'scripts/ci-metrics.sh', 'scripts/ci-metrics.php',
        'scripts/surface-cli.sh', 'scripts/plugins.php',
    ];
    return array_combine($files, array_map(fn($name) => hash_file('sha256', ROOT . "/$name"), $files));
}

function releaseDigest(ZipArchive $zip, string $group, string $sha): string
{
    ensure(isset(LINUX_INPUTS[$group]) && $sha === LINUX_INPUTS[$group][1], 'Different benchmark revision');
    $read = static function (string $name) use ($zip): string {
        $stat = $zip->statName("release/$name");
        ensure($stat && $stat['size'] > 0 && $stat['size'] < 2048, "Unexpected $name size");
        return $zip->getFromIndex($stat['index']);
    };
    ensure(preg_match('/^1\.0\.0-rc\.6 ([0-9a-f]{64})\n$/D', $read('install-linux-x64.txt'), $match) === 1,
        'Invalid offline manifest');
    $sdk = $match[1];
    ensure($sdk === LINUX_INPUTS[$group][6], 'Different Linux SDK');
    $index = ['schema' => 1, 'releases' => [['version' => '1.0.0-rc.6', 'artifacts' => [
        'linux-x64' => ['url' => 'surface-sdk-linux-x64.zip', 'sha256' => $sdk],
    ]]]];
    if ($group === 'after') {
        $index['integration'] = $sha;
    }
    $actual = json_decode($read('release-index.json'), true, flags: JSON_THROW_ON_ERROR);
    ksort($index, SORT_STRING);
    ksort($actual, SORT_STRING);
    ensure($actual === $index, 'Wrong SDK channel or checksum');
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

function measuredBundle(string $path, int $bytes, bool $withInfo): array
{
    $id = file_get_contents("$path/app-id");
    ensure($id === LINUX_APP_ID . "\n", 'Different application ID');
    $info = "$path/app-info.json";
    if ($withInfo) {
        ensure((array) readJson($info) === [
            'id' => LINUX_APP_ID, 'name' => 'Тест App', 'version' => '0.1.0', 'build' => 1, 'development' => true,
        ], 'Different application metadata');
    } else {
        ensure(!file_exists($info) && !is_link($info), 'Unexpected application metadata');
    }
    $total = 0;
    $entries = [];
    foreach (filesIn($path) as $name => $file) {
        $total += $length = filesize($file);
        $entries[rcPath($name)] = [$length, fileperms($file) & 0777, hash_file('sha256', $file)];
    }
    ksort($entries, SORT_STRING);
    ensure($total === $bytes && isset($entries['surface'], $entries['app-id']), 'Changed exported files');
    return ['bytes' => $bytes, 'files' => count($entries), 'digest' => hash('sha256', testReportJson($entries))];
}

// Run the unmodified timing fixture in its own process. Inspect its two
// exports after the timing windows, before TestDisplay's shutdown cleanup.
function measureBlock(string $dir, string $group): void
{
    ensure(getenv('SURFACE_APP_ID') === LINUX_APP_ID && !file_exists($dir), 'Wrong block setup');
    $argv = [ROOT . '/tests/linux-metrics.php', $dir, (string) LINUX_SAMPLES];
    require ROOT . '/tests/linux-metrics.php';
    $data = linuxMetrics("$dir/metrics.json");
    testReport("$dir/exports.json", [
        'id' => LINUX_APP_ID,
        'native' => measuredBundle($bundle, $data->bundleBytes, $group === 'after'),
        'web' => measuredBundle($export, $data->webBundleBytes, false),
    ]);
}

function measuredExports(object $exports, object $data): array
{
    ensure(array_keys((array) $exports) === ['id', 'native', 'web'] && $exports->id === LINUX_APP_ID,
        'Different benchmark application');
    foreach (['native' => 'bundleBytes', 'web' => 'webBundleBytes'] as $type => $field) {
        $row = $exports->$type;
        ensure(array_keys((array) $row) === ['bytes', 'files', 'digest'] && $row->bytes === $data->$field
            && is_int($row->files) && $row->files > 2 && is_string($row->digest)
            && preg_match('/^[0-9a-f]{64}$/D', $row->digest), "Invalid $type export");
    }
    return (array) $exports;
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
    $samples = $bundles = [];
    foreach (LINUX_INPUTS as $group => [$run, $sha, $tree, $job, $upload, $zip]) {
        $producer = $producers->$group;
        $release = $producer->files->{'release/surface-sdk-linux-x64.zip'};
        ensure($producer->sha === $sha && $producer->run === $run && $producer->tree === $tree
            && $producer->job->id === $job && $producer->artifact->id === $upload && $producer->artifact->digest === "sha256:$zip"
            && hash_file('sha256', "$base/$group/release/surface-sdk-linux-x64.zip") === $release
            && file_get_contents("$base/$group/release/install-linux-x64.txt") === "1.0.0-rc.6 $release\n"
            && $release === LINUX_INPUTS[$group][6],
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
        $exports = measuredExports(readJson("$dir/exports.json"), $data);
        $fingerprint = hash('sha256', testReportJson($exports));
        $bundles[$group] ??= $fingerprint;
        ensure($fingerprint === $bundles[$group], "Different application files or modes in block $block");
        $samples[$group][] = $data;
        $result['blocks'][] = ['group' => $group, 'metrics' => $data->sha256, 'exports' => $exports,
            'screens' => sampleImages($dir, $review)];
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
if ($argv[1] === 'measure' || preg_match('/^block:([0-7])$/D', $argv[1], $match)) {
    ensure(!getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN') && getenv('SURFACE_TEST_LOOPBACK_NS') === readlink('/proc/self/ns/net')
        && trim(output(['ip', 'route'])) === '' && getenv('HOME') === "$base/home", 'Expected an isolated test environment');
    if ($argv[1] !== 'measure') {
        $block = (int) $match[1];
        $group = LINUX_SERIES[$block];
        ensure(getenv('SURFACE_SDK') === "$base/$group/Surface SDK Ω/surface", 'Unexpected block SDK');
        measureBlock("$output/$block-$group", $group);
        return;
    }
    foreach (LINUX_SERIES as $block => $group) {
        echo "Block $block $group\n";
        $env = ['SURFACE_SDK' => "$base/$group/Surface SDK Ω/surface", 'SURFACE_APP_ID' => LINUX_APP_ID] + getenv();
        echo output([PHP_BINARY, 'scripts/ci-metrics.php', "block:$block"], ROOT, $env);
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
