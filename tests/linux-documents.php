<?php

declare(strict_types=1);

require __DIR__ . '/display.php';

[, $bundle, $artifacts] = $argv;
$ui = new TestDisplay($artifacts);
$ui->env =
    [
        'PATH' => getenv('PATH'),
        'LANG' => 'C.UTF-8',
        'HOME' => $ui->dir,
        'XDG_CONFIG_HOME' => "$ui->dir/config",
        'XDG_RUNTIME_DIR' => "$ui->dir/xdg",
        'GTK_USE_PORTAL' => '0',
        'GTK_A11Y' => 'none',
        'GIO_USE_VFS' => 'local',
        'GIO_USE_VOLUME_MONITOR' => 'unix',
        'DBUS_SESSION_BUS_ADDRESS' => 'disabled:',
        'GSETTINGS_BACKEND' => 'memory',
    ] + array_intersect_key($ui->env, array_flip([
        'DISPLAY',
        'SURFACE_TEST_DISPLAY',
        'XAUTHORITY',
        'GDK_BACKEND',
        'XDG_CACHE_HOME',
        'XDG_DATA_HOME',
    ]));
mkdir($ui->env['XDG_RUNTIME_DIR'], 0700);
if ($bundle === '--build') {
    $project = "$ui->dir/Documents";
    $bundle = "$ui->dir/Standalone";
    $env =
        $ui->env
        + [
            'TMPDIR' => $ui->dir,
            'COMPOSER_DISABLE_NETWORK' => '1',
        ]
        + array_intersect_key(getenv(), array_flip(['SURFACE_LOCAL_RELEASE', 'SURFACE_PLUGIN_CACHE']));
    output([SDK, 'new', $project], $ui->dir, $env);
    output([SDK, 'plugin', 'add', 'files', 'screenshots', 'share', 'haptics'], $project, $env);
    copy(__DIR__ . '/runtime/plugin-extensions/app.php', "$project/app.php");
    output([SDK, 'build', $project, $bundle], $ui->dir, $env);
    removeTree($project);
}
$program = realpath("$bundle/surface");
ensure($program && is_executable($program), 'Pass --build or a standalone plugin-extensions app');
writeJson("$ui->artifacts/inputs.json", [
    'hostSha256' => hash_file('sha256', "$bundle/surface.bin"),
    'probeSha256' => hash_file('sha256', __FILE__),
    'appSha256' => hash_file('sha256', "$bundle/app/app.php"),
    'filesSha256' => hash_file('sha256', "$bundle/lib/plugins/libsurface_plugin_files.so"),
]);
$single = "$ui->dir/Alpha.txt";
file_put_contents($single, "Surface Alpha\n");
$title = 'Extension checks';
$ui->start([$program], $title, 'app');
$ui->visible('ready', 'Ready');
$press = static function (string $label) use ($ui): void {
    // The narrow strip excludes the rounded edges of the blue buttons.
    $shot = $ui->shot("press-$label");
    $crop = "$ui->dir/buttons.png";
    run([
        'magick',
        $shot,
        '-crop',
        '124x445+24+45',
        '+repage',
        '-colorspace',
        'gray',
        '-negate',
        '-resize',
        '300%',
        $crop,
    ]);
    $point = position(words($crop, 6), $label);
    ensure($point !== null, "Missing button $label");
    $ui->command('click', 24 + intdiv($point[0], 3), 45 + intdiv($point[1], 3));
};
$select = static function (string $label, string $path, string $name, string $expect) use ($ui, $title, $press): void {
    $press($label);
    $ui->focus('Select a file');
    $ui->shot("$name-dialog");
    if ($path === '') {
        $ui->command('key', 'escape');
    } else {
        $ui->command('key', 'ctrl', 'l');
        $ui->type($path);
        usleep(600000);
        $ui->command('key', 'enter');
        if (is_dir($path)) {
            // Recent can still show earlier picks while GTK changes folders.
            // Require a case-specific filename next to a size or type column,
            // so the location entry's autocomplete popup cannot count as a row.
            $point = until(
                static function () use ($ui, $name): ?array {
                    $items = words($ui->shot("$name-folder"));
                    foreach ($items as $item) {
                        if (strtolower($item['text']) !== $name) {
                            continue;
                        }
                        foreach ($items as $column) {
                            if (
                                abs($column['y'] - $item['y']) < $item['height']
                                && $column['x'] > $item['x']
                                && in_array(strtolower($column['text']), ['text', 'bytes', 'mb'], true)
                            ) {
                                return [$item['x'], $item['y']];
                            }
                        }
                    }
                    return null;
                },
                'Document list in GTK dialog',
                8,
            );
            $ui->command('click', ...$point);
            usleep(250000);
            $ui->command('key', 'ctrl', 'a');
            usleep(300000);
            $ui->shot("$name-selection");
            $ui->command('key', 'enter');
        }
    }
    usleep(500000);
    $ui->focus($title);
    $ui->visible($name, $expect);
    echo "$name: $expect\n";
};
$stream = "$ui->dir/stream_input.txt";
file_put_contents($stream, str_repeat("Surface sample\n", 8000));
$select('Stream', '', 'stream-cancel', 'Cancelled');
$select('Stream', $stream, 'stream', 'Stream and close verified');
file_put_contents($stream, str_repeat("Surface sample\n", 80000));
$select('Stream', $stream, 'large-stream', 'Large stream verified');
file_put_contents($stream, str_repeat("\0", 100000));
$select('Stream', $stream, 'wrong-type', 'does not match');
file_put_contents($stream, str_repeat("Surface sample\n", 8000));
$select('Stream', $stream, 'stream-retry', 'Stream and close verified');
$select('Multiple', '', 'cancel', 'Cancelled');
$select('Single', $single, 'single', 'Alpha verified');
foreach ([
    'multi' => 'Both documents verified',
    'limit' => 'Too many documents',
    'total' => 'at most 1 MiB',
    'retry' => 'Both documents verified',
] as $name => $expected) {
    $files = temporary($ui->dir, 'docs-');
    file_put_contents("$files/Alpha $name sample.txt", "Surface Alpha\n");
    file_put_contents("$files/Bravo $name | Ω.txt", $name === 'total' ? str_repeat('b', 1048572) : "Surface Bravo\n");
    $select($name === 'limit' ? 'Limit' : 'Multiple', $files, $name, $expected);
}
$press('Message');
$ui->visible('target', 'does not report');
$press('Observe');
$ui->visible('recording', 'recording events require');
$ui->close();
echo "Streaming, single, multi-selection, cancellation, limits, retry and desktop limitations passed\n";
