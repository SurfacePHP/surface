<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/rc-artifacts.php';
require_once __DIR__ . '/process.php';

const MEDIA_APP = 'dev.surfacephp.mediachecks';

const MEDIA_REPORTS = ROOT . '/reports/media';

const MEDIA_FILES = [
    'tests/runtime/mobile-media/app.php',
    'tests/mobile-media.php',
    'tests/android-media.php',
    'tests/ci-media.sh',
    'tests/media-fixtures.php',
    'tests/verify-media.php',
    'tests/run-android-emulator.sh',
    'tests/android.php',
    'tests/simulator.php',
    'tests/ios-simulator.php',
    'packages/managed.php',
    'scripts/verify-media.php',
    '.github/workflows/v1-plugins.yml',
];

function mediaIdentity(): array
{
    $commit = trim(output(['git', 'rev-parse', 'HEAD'], ROOT));
    $run = (int) getenv('GITHUB_RUN_ID');
    ensure(
        getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
        && getenv('GITHUB_REPOSITORY') === RC_REPO
        && getenv('GITHUB_EVENT_NAME') === 'push'
        && getenv('GITHUB_SHA') === $commit
        && $run > 0
        && (string) $run === getenv('GITHUB_RUN_ID')
        && !getenv('GH_TOKEN')
        && !getenv('GITHUB_TOKEN'),
        'Use the hosted mobile checks',
    );
    $catalogs = [];
    foreach (['catalog' => 'BASE_SHA', 'extra' => 'EXTRA_SHA'] as $key => $var) {
        $sha = getenv($var);
        ensure(
            is_string($sha)
            && preg_match('/^[0-9a-f]{64}$/D', $sha)
            && hash_file('sha256', ROOT . "/delivery/$key/catalog.json") === $sha,
            "Different producer catalog: $key",
        );
        $catalogs[$key] = $sha;
    }
    return compact('commit', 'run', 'catalogs');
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
    $extra = ROOT . '/delivery/extra';
    ensure(in_array($target, ['android', 'ios'], true), 'Wrong target');
    $identity = mediaIdentity();
    // Reuse the Composer installation only after both persistence phases.
    // The media app gets its own ID and an empty application container.
    ensure(
        realpath($project) === $project
        && !file_exists(MEDIA_REPORTS)
        && !is_link(MEDIA_REPORTS)
        && !file_exists("$project/sample.php")
        && !is_link("$project/sample.php")
        && realpath("$project/app.php") === "$project/app.php"
        && hash_file('sha256', "$project/app.php") === hash_file('sha256', ROOT . '/packages/mobile/app.php')
        && is_file(ROOT . '/reports/probe-1.json')
        && is_file(ROOT . '/reports/probe-2.json'),
        'Expected the original two-launch application',
    );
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
        MEDIA_REPORTS . '/input.json',
        compact('target', 'sources', 'packages') + $identity + ['jpeg' => hash('sha256', $raw)],
    );
    ensure(file_put_contents(MEDIA_REPORTS . '/sample.jpg', $raw) === strlen($raw), 'Missing image');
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

function mediaCheckInput(string $folder, string $target, array $rows, array $identity): array
{
    $input = readJson("$folder/input.json");
    $jpeg = file_get_contents("$folder/sample.jpg");
    ensure(
        array_keys((array) $input) === ['target', 'sources', 'packages', 'commit', 'run', 'catalogs', 'jpeg']
        && $input->commit === $identity['commit']
        && $input->run === $identity['run']
        && (array) $input->catalogs === $identity['catalogs']
        && $input->target === $target
        && $input->jpeg === hash('sha256', $jpeg)
        && strlen($jpeg) < 8192
        && !str_contains($jpeg, "Exif\0")
        && array_slice(getimagesizefromstring($jpeg), 0, 3) === [48, 32, IMAGETYPE_JPEG]
        && array_keys((array) $input->sources) === MEDIA_FILES
        && count((array) $input->packages) === 50,
        'Different test inputs',
    );
    // GD may use different JPEG encoders on the producer and observer.
    // Validate the decoded fixture independently of that implementation.
    $source = imagecreatefromstring($jpeg);
    for ($y = 0; $y < 32; ++$y) {
        for ($x = 0; $x < 48; ++$x) {
            $tone = 20 + (40 * (intdiv($x, 16) + (3 * intdiv($y, 16))));
            $pixel = imagecolorsforindex($source, imagecolorat($source, $x, $y));
            ensure(
                abs($pixel['red'] - $tone) <= 2
                && abs($pixel['green'] - $tone) <= 2
                && abs($pixel['blue'] - $tone) <= 2,
                'Different source JPEG',
            );
        }
    }
    foreach ($input->sources as $path => $digest) {
        ensure(rcPath($path) === $path && $digest === hash_file('sha256', ROOT . "/$path"), 'Different test script');
    }
    return mediaCheckCrops($rows[0], $jpeg);
}

function reportMediaCrops(string $target, array $images): void
{
    echo "PASS $target: invalid JPEG, 8 bounds rejections, 8 EXIF orientations, $images[pixels] decoded pixels\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
$folder = realpath(getenv('RUNNER_TEMP'));
ensure(is_string($folder) && $folder !== '/' && is_dir($folder), 'Missing runner folder');
if ($argv[1] === 'project') {
    mediaProject($folder, $argv[2]);
    return;
}
ensure($argv[1] === 'ios', 'Expected iOS report');
$dir = MEDIA_REPORTS;
$rows = readJson("$dir/media.json");
ensure(count($rows) === 1, 'Unexpected iOS interaction');
$images = mediaCheckInput($dir, 'ios', $rows, mediaIdentity());
reportMediaCrops('ios', $images);
testReport(
    "$dir/results.json",
    compact('images')
    + ['input' => hash_file('sha256', "$dir/input.json"), 'observations' => hash_file('sha256', "$dir/media.json")],
);
echo 'PASS iOS simulator: ', hash_file('sha256', "$dir/results.json"), "\n";
