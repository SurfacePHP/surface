<?php

declare(strict_types=1);

require __DIR__ . '/display.php';

$ui = new TestDisplay($argv[1]);
$dir = $ui->dir;
$env = array_intersect_key($ui->env, array_flip([
    'PATH',
    'DISPLAY',
    'SURFACE_TEST_DISPLAY',
    'XAUTHORITY',
    'GDK_BACKEND',
    'XDG_CACHE_HOME',
    'XDG_DATA_HOME',
    'SURFACE_LOCAL_RELEASE',
    'TESSDATA_PREFIX',
])) + [
    'HOME' => $dir,
    'LANG' => 'C.UTF-8',
    'TMPDIR' => $dir,
    'XDG_RUNTIME_DIR' => "$dir/run",
    'SURFACE_DATA_DIR' => $dir,
    'COMPOSER_DISABLE_NETWORK' => '1',
    'GTK_USE_PORTAL' => '0',
    'GTK_A11Y' => 'none',
    'GSETTINGS_BACKEND' => 'memory',
    'GIO_USE_VFS' => 'local',
    'GIO_USE_VOLUME_MONITOR' => 'unix',
    'DBUS_SESSION_BUS_ADDRESS' => 'disabled:',
];
mkdir("$dir/run", 0700);
touch("$dir/fixture");
output([SDK, 'new', "$dir/App"], $dir, $env);
output([SDK, 'plugin', 'add', 'photos'], "$dir/App", $env);
copy(__DIR__ . '/runtime/photos/app.php', "$dir/App/app.php");
output([SDK, 'build', "$dir/App", "$dir/Standalone"], $dir, $env);
removeTree("$dir/App");
$ui->env = $env;
$source = ROOT . '/plugins/qr-scanner/native/desktop/code.png';
mkdir("$dir/test_images");
run(['magick', $source, '-resize', '320x160!', "$dir/test_images/Alpha.png"]);
run(['magick', $source, '-resize', '160x320!', '-quality', '95', "$dir/test_images/Bravo Ω.jpg"]);
copy("$dir/test_images/Bravo Ω.jpg", "$dir/sample.jpg");
file_put_contents("$dir/bad.png", "wrong type\n");
$large = fopen("$dir/large.png", 'xb');
ensure(ftruncate($large, (16 * 1024 * 1024) + 1), 'Cannot prepare size test');
fclose($large);
writeJson("$ui->artifacts/inputs.json", [
    'hostSha256' => hash_file('sha256', "$dir/Standalone/surface.bin"),
    'appSha256' => hash_file('sha256', "$dir/Standalone/app/app.php"),
    'probeSha256' => hash_file('sha256', __FILE__),
    'sourceSha256' => hash_file('sha256', $source),
    'pngSha256' => hash_file('sha256', "$dir/test_images/Alpha.png"),
    'jpegSha256' => hash_file('sha256', "$dir/sample.jpg"),
]);
$title = 'Photo selection';
$ui->start(["$dir/Standalone/surface"], $title);
$ui->visible('ready', 'Ready');
$failures = [];
$step = 0;
foreach ([
    'cancel' => ['', 'Cancelled'],
    'scale' => ['test_images/Alpha.png', 'Selected 1'],
    'original' => ['test_images/Alpha.png', 'Selected 1'],
    'invalid' => ['bad.png', 'Rejected'],
    'multiple' => ['test_images', 'Selected 2'],
    'quality' => ['sample.jpg', 'Selected 1'],
    'size' => ['large.png', 'Withheld'],
    'retry' => ['sample.jpg', 'Selected 1'],
] as $case => [$path, $expected]) {
    file_put_contents("$dir/case", $case);
    $ui->command('click', 66, 80);
    $ui->focusDialog();
    $ui->shot("$case-picker");
    if ($path === '') {
        $ui->command('key', 'escape');
    } else {
        $ui->command('key', 'ctrl', 'l');
        $ui->type("$dir/$path");
        usleep(600000);
        $ui->command('key', 'enter');
        if ($case === 'multiple') {
            // The first entry is selected in blue and sometimes unreadable to OCR.
            $point = until(static fn() => position(words($ui->shot('folder')), 'Bravo'), 'Image list in GTK dialog', 8);
            $ui->command('click', ...$point);
            usleep(200000);
            $ui->command('key', 'ctrl', 'a');
            usleep(300000);
            $ui->command('key', 'enter');
        }
    }
    ++$step;
    until(
        static fn() => is_file("$dir/results.jsonl") && count(file("$dir/results.jsonl")) >= $step,
        "Answer $case",
        12,
    );
    $lines = file("$dir/results.jsonl");
    ensure(count($lines) === $step, "Duplicate answer $case");
    $reply = json_decode($lines[$step - 1], true, flags: JSON_THROW_ON_ERROR);
    ensure($reply['case'] === $case, "Out of order: $case");
    copy("$dir/results.jsonl", "$ui->artifacts/results.jsonl");
    $ui->focus($title);
    $ui->shot($case);
    try {
        $items = $reply['images'];
        ensure(($case === 'invalid') === is_string($reply['error']), "Unexpected error state for $case");
        if ($case === 'size') {
            ensure(
                count($items) === 1
                && $items[0]['status'] === 'tooLarge'
                && !isset($items[0]['sha256'])
                && $items[0]['size'] === filesize("$dir/large.png"),
                'Large image not withheld',
            );
        } elseif ($case === 'invalid' || $case === 'cancel') {
            ensure($items === [], "Unexpected image on $case");
        } else {
            ensure(count($items) === ($case === 'multiple' ? 2 : 1), "Selection count for $case");
            if ($case === 'multiple') {
                $names = array_column($items, 'name');
                sort($names);
                ensure($names === ['Alpha.png', 'Bravo Ω.jpg'], 'Both selected names expected');
            }
            foreach ($items as $i => $item) {
                $png = $item['mime'] === 'image/png';
                $dimensions = $png ? [64, 32] : [32, 64];
                if ($case === 'original' || $case === 'quality') {
                    $dimensions = $png ? [320, 160] : [160, 320];
                }
                ensure(
                    $item['status'] === 'read' && [$item['width'], $item['height']] === $dimensions,
                    "Wrong dimensions for $case",
                );
                $actual = getimagesize("$dir/returned-$i");
                ensure(
                    $actual
                    && [$actual[0], $actual[1]] === $dimensions
                    && $actual['mime'] === $item['mime']
                    && in_array($item['mime'], ['image/jpeg', 'image/png'], true),
                    "Content mismatch for $case",
                );
                run(['magick', "$dir/returned-$i", 'null:']);
                if ($case === 'original' || $case === 'quality') {
                    ensure(
                        ($case === 'original') === ($item['sha256'] === hash_file('sha256', "$dir/$path")),
                        "Encoding mismatch for $case",
                    );
                }
            }
        }
        $ui->visible($case, $expected);
        echo "$case: $expected\n";
    } catch (Throwable $error) {
        $failures[] = $error->getMessage();
        echo "$case: " . $error->getMessage() . "\n";
    }
}
$ui->close();
ensure(!$failures, implode(', ', $failures));
echo "Photos picker, validation, resize, quality, selection, cancellation and retry passed\n";
