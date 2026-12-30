<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/rc-artifacts.php';
require_once __DIR__ . '/process.php';

const MEDIA_SOURCE = 'f92ee338e8303392b08cece3ef944103c6f9e41d';

const MEDIA_RUN = 52787942727;

const MEDIA_UPLOAD = 18256766875;

const MEDIA_SHA = '5224d0b5b3e1fef8e99053dc55b84d820ce6c4c8435e6fe5dde4ef730cab30d9';

const MEDIA_BASE = '6f268f83ad46a18ae5283ff4b7ae0a65238d4b63f6a03967f6419c10cbcc038f';

const MEDIA_EXTRA = 'dccbb92efacdfd92868f2a7fb5e784918d54ca7d520ae35d327077842512aa64';

const MEDIA_APP = 'dev.surfacephp.mediachecks';

const MEDIA_FILES = [
    'tests/runtime/mobile-media/app.php',
    'tests/mobile-media.php',
    'tests/android-media.php',
    'tests/ci-media.sh',
    'tests/media-fixtures.php',
    'tests/run-android-emulator.sh',
    'tests/android.php',
    'tests/simulator.php',
    'packages/managed.php',
    '.github/workflows/v1-media.yml',
];

function mediaCatalog(string $folder): void
{
    $run = rcGet('runs/' . MEDIA_RUN);
    rcRepository($run);
    $job = rcGet('jobs/163393395140');
    $item = rcGet('artifacts/' . MEDIA_UPLOAD);
    $origin = $item->workflow_run;
    ensure(
        $run->id === MEDIA_RUN
        && $run->head_sha === MEDIA_SOURCE
        && $run->head_branch === 'ci/v1-integration'
        && $run->workflow_id === 470483903
        && $run->conclusion === 'success'
        && $run->event === 'push'
        && $job->id === 163393395140
        && $job->name === 'catalogs'
        && $job->head_sha === MEDIA_SOURCE
        && $job->run_id === MEDIA_RUN
        && $job->run_attempt === 1
        && $job->conclusion === 'success'
        && $job->runner_group_id === 0
        && $job->runner_id > 0
        && $job->labels === ['ubuntu-24.04']
        && $origin->head_sha === MEDIA_SOURCE
        && $origin->head_branch === $run->head_branch
        && $origin->id === MEDIA_RUN
        && $origin->repository_id === RC_REPO_ID
        && $origin->head_repository_id === RC_REPO_ID
        && $item->id === MEDIA_UPLOAD
        && $item->name === 'public-plugin-catalogs'
        && !$item->expired
        && $item->digest === 'sha256:' . MEDIA_SHA
        && $item->size_in_bytes === 899387
        && rcTimestamp($job->started_at) <= rcTimestamp($item->created_at)
        && rcTimestamp($item->created_at) <= rcTimestamp($job->completed_at),
        'Unexpected catalog or producing job',
    );
    $receipt = (object) ['run' => MEDIA_RUN, 'artifact' => $item];
    $log = rcVerifyUpload($receipt, rcApi("jobs/$job->id/logs"));
    $zip = "$folder/public.zip";
    rcApi("artifacts/$item->id/zip", $zip, $item->size_in_bytes);
    ensure(filesize($zip) === $item->size_in_bytes && hash_file('sha256', $zip) === MEDIA_SHA, 'Different archive');
    rcUnpack($zip, "$folder/delivery", null, new RcStream(1));
    ensure(
        hash_file('sha256', "$folder/delivery/catalog/catalog.json") === MEDIA_BASE
        && hash_file('sha256', "$folder/delivery/extra/catalog.json") === MEDIA_EXTRA,
        'Different catalogs',
    );
    echo "Original mobile input: $run->head_sha job $job->id log $log artifact $item->id $item->digest\n";
}

// Three columns and two rows of different luminance values. The orientation
// markers are added inside the app, so the original JPEG has no EXIF metadata.
function mediaJpeg(): string
{
    $image = imagecreatetruecolor(48, 32);
    for ($i = 0; $i < 6; ++$i) {
        $x = ($i % 3) * 16;
        $y = intdiv($i, 3) * 16;
        $tone = 20 + ($i * 40);
        imagefilledrectangle($image, $x, $y, $x + 15, $y + 15, imagecolorallocate($image, $tone, $tone, $tone));
    }
    ob_start();
    ensure(imagejpeg($image, null, 100), 'Cannot encode sample');
    $jpeg = ob_get_clean();
    ensure(str_starts_with($jpeg, "\xff\xd8\xff") && !str_contains($jpeg, "Exif\0"), 'Unexpected sample metadata');
    return $jpeg;
}

function mediaProject(string $folder, string $target): void
{
    $project = "$folder/mobile";
    $extra = "$folder/delivery/extra";
    ensure(in_array($target, ['android', 'ios'], true), 'Wrong target');
    run([PHP_BINARY, 'packages/managed.php', "$folder/delivery", MEDIA_BASE, MEDIA_EXTRA, $project], ROOT);
    $meta = readJson("$extra/catalog.json");
    $installed = array_column(readJson("$project/vendor/composer/installed.json")->packages, 'version', 'name');
    $packages = [];
    foreach ($meta->packages as $name => $entry) {
        $slug = basename($name);
        $path = "$extra/packages/$slug-$entry->version.zip";
        ensure(
            $name === "surfacephp/$slug"
            && $installed[$name] === $entry->version
            && hash_file('sha256', $path) === $entry->sha256,
            "Unexpected package: $slug",
        );
        $zip = new ZipArchive();
        ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Cannot read package');
        foreach (rcZipMembers($zip, true) as $member => [$index, , , $directory]) {
            if ($directory) {
                continue;
            }
            $file = "$project/vendor/$name/$member";
            ensure(
                realpath($file) === $file && hash_file('sha256', $file) === hash('sha256', $zip->getFromIndex($index)),
                "Different installed file: $slug/$member",
            );
        }
        $zip->close();
        $packages[$slug] = $entry->sha256;
    }
    ensure(count($installed) === 50 && count($packages) === 50, 'Incomplete installation');
    $raw = mediaJpeg();
    $data = "<?php\nreturn '" . base64_encode($raw) . "';\n";
    ensure(
        file_put_contents("$project/sample.php", $data) === strlen($data)
        && copy(__DIR__ . '/runtime/mobile-media/app.php', "$project/app.php"),
        'Cannot stage test application',
    );
    $sources = [];
    foreach (MEDIA_FILES as $name) {
        $sources[$name] = hash_file('sha256', ROOT . "/$name");
    }
    testReport(
        ROOT . '/reports/input.json',
        compact('target', 'sources', 'packages')
        + [
            'commit' => trim(output(['git', 'rev-parse', 'HEAD'], ROOT)),
            'source' => MEDIA_SOURCE,
            'run' => MEDIA_RUN,
            'upload' => MEDIA_UPLOAD,
            'sha256' => MEDIA_SHA,
            'jpeg' => hash('sha256', $raw),
        ],
    );
    ensure(file_put_contents(ROOT . '/reports/sample.jpg', $raw) === strlen($raw), 'Missing image');
    run([PHP_BINARY, 'scripts/mobile.php', $target, $project], ROOT);
    echo 'Verified 50 installed Composer ZIPs; entry SHA-256 ', hash_file('sha256', "$project/app.php"), "\n";
}

function mediaCheckCrops(object $row, string $jpeg): array
{
    ensure(
        array_keys((array) $row) === ['name', 'base', 'invalid', 'images']
        && $row->name === 'Crops'
        && $row->base === hash('sha256', $jpeg)
        && $row->invalid === 'invalid'
        && array_is_list($row->images)
        && count($row->images) === 8
        && array_column($row->images, 'orientation') === range(1, 8),
        'Missing native crops or invalid JPEG response',
    );
    // Expected positions are specified directly in display coordinates.
    $views = ['ABCDEF', 'CBAFED', 'FEDCBA', 'DEFABC', 'ADBECF', 'DAEBFC', 'FCEBDA', 'CFBEAD'];
    $pixels = 0;
    $outputs = [];
    foreach ($row->images as $image) {
        ensure(
            array_keys((array) $image) === ['orientation', 'input', 'bounds', 'png']
            && is_string($image->png)
            && strlen($image->png) <= 22000,
            'Unexpected crop fields',
        );
        $i = $image->orientation;
        $marker =
            hex2bin('ffd8ffe1002245786966000049492a000800000001001201030001000000') . chr($i) . str_repeat("\0", 7);
        $raw = base64_decode($image->png, true);
        ensure(
            $image->input === hash('sha256', $marker . substr($jpeg, 2))
            && $image->bounds === 'bounds'
            && is_string($raw)
            && strlen($raw) < 16384
            && str_starts_with($raw, "\x89PNG\r\n\x1a\n")
            && base64_encode($raw) === $image->png,
            "Unexpected input, boundary or PNG: $i",
        );
        [$w, $h] = $i <= 4 ? [42, 22] : [26, 38];
        ensure(
            array_slice(getimagesizefromstring($raw), 0, 3) === [$w, $h, IMAGETYPE_PNG],
            "Wrong rotated dimensions: $i",
        );
        $bitmap = imagecreatefromstring($raw);
        for ($y = 0; $y < $h; ++$y) {
            for ($x = 0; $x < $w; ++$x) {
                $index = (intdiv($y + 5, 16) * ($i <= 4 ? 3 : 2)) + intdiv($x + 3, 16);
                $gray = 20 + (40 * (ord($views[$i - 1][$index]) - ord('A')));
                $color = imagecolorsforindex($bitmap, imagecolorat($bitmap, $x, $y));
                ensure(
                    $color['alpha'] === 0
                    && abs($color['red'] - $gray) <= 3
                    && abs($color['green'] - $gray) <= 3
                    && abs($color['blue'] - $gray) <= 3,
                    "Wrong oriented pixel: $i at $x,$y expected $gray, got " . json_encode($color),
                );
                ++$pixels;
            }
        }
        $outputs[] = hash('sha256', $raw);
    }
    ensure(count(array_unique($outputs)) === 8 && $pixels === 7648, 'Repeated crop or incomplete pixel coverage');
    return compact('pixels', 'outputs');
}

function mediaCheckInput(string $folder, string $target, array $rows): array
{
    $input = readJson("$folder/input.json");
    $jpeg = file_get_contents("$folder/sample.jpg");
    ensure(
        $input->source === MEDIA_SOURCE
        && $input->run === MEDIA_RUN
        && $input->upload === MEDIA_UPLOAD
        && $input->sha256 === MEDIA_SHA
        && $input->target === $target
        && $input->jpeg === hash('sha256', $jpeg)
        && array_keys((array) $input->sources) === MEDIA_FILES
        && count((array) $input->packages) === 50
        && $input->commit === trim(output(['git', 'rev-parse', 'HEAD'], ROOT)),
        'Different test inputs',
    );
    foreach ($input->sources as $path => $digest) {
        ensure(rcPath($path) === $path && $digest === hash_file('sha256', ROOT . "/$path"), 'Different test script');
    }
    $images = mediaCheckCrops($rows[0], $jpeg);
    echo "PASS $target: invalid JPEG, 8 bounds rejections, 8 EXIF orientations, $images[pixels] decoded pixels\n";
    return $images;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
ensure(
    getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
    && getenv('GITHUB_REPOSITORY') === RC_REPO
    && getenv('GITHUB_REF_NAME') === 'ci/v1-media'
    && !getenv('GITHUB_TOKEN'),
    'Use the hosted mobile checks',
);
$folder = realpath(getenv('RUNNER_TEMP'));
ensure(is_string($folder) && $folder !== '/' && is_dir($folder), 'Missing runner folder');
if ($argv[1] === 'download') {
    mediaCatalog($folder);
    return;
}
ensure(!getenv('GH_TOKEN'), 'Unexpected API credential');
if ($argv[1] === 'source') {
    ensure(
        trim(output(['git', 'merge-base', 'HEAD', MEDIA_SOURCE], ROOT)) === MEDIA_SOURCE
        && trim(output(['git', 'rev-parse', MEDIA_SOURCE . '^{tree}'], ROOT))
            === '6c7ea12171149a7a70b7e02041a053ce6fc8cb53'
        && output(['git', 'rev-list', '--merges', MEDIA_SOURCE . '..HEAD'], ROOT) === '',
        'Expected the reviewed integration base without merges',
    );
    $paths = MEDIA_FILES;
    $changes = explode("\n", trim(output(['git', 'diff', '--name-only', MEDIA_SOURCE, 'HEAD'], ROOT)));
    $expected = array_diff($paths, [
        'tests/run-android-emulator.sh',
        'tests/android.php',
        'tests/simulator.php',
        'packages/managed.php',
    ]);
    sort($expected, SORT_STRING);
    ensure(
        $changes === $expected && output(['git', 'status', '--porcelain', '-uall'], ROOT) === '',
        'Unexpected media changes',
    );
    return;
}
if ($argv[1] === 'project') {
    mediaProject($folder, $argv[2]);
    return;
}
ensure($argv[1] === 'ios', 'Expected iOS report');
$dir = ROOT . '/reports';
$rows = readJson("$dir/media.json");
ensure(count($rows) === 1, 'Unexpected iOS interaction');
$images = mediaCheckInput($dir, 'ios', $rows);
testReport(
    "$dir/results.json",
    compact('images')
    + ['input' => hash_file('sha256', "$dir/input.json"), 'observations' => hash_file('sha256', "$dir/media.json")],
);
echo 'PASS iOS simulator: ', hash_file('sha256', "$dir/results.json"), "\n";
