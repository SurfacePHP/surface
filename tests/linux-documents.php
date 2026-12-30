<?php

declare(strict_types=1);

require __DIR__ . '/display.php';
require __DIR__ . '/document-rows.php';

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
        'SURFACE_DATA_DIR' => $ui->dir,
    ] + array_intersect_key($ui->env, array_flip([
        'DISPLAY',
        'SURFACE_TEST_DISPLAY',
        'XAUTHORITY',
        'GDK_BACKEND',
        'XDG_CACHE_HOME',
        'XDG_DATA_HOME',
    ]));
mkdir($ui->env['XDG_RUNTIME_DIR'], 0700);
touch("$ui->dir/document-fixture");
register_shutdown_function(static function () use ($artifacts): void {
    if (is_file("$artifacts/documents.jsonl")) {
        echo implode('', array_slice(file("$artifacts/documents.jsonl"), -3));
    }
});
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
    'rowsSha256' => hash_file('sha256', __DIR__ . '/document-rows.php'),
    'pointerSha256' => hash_file('sha256', __DIR__ . '/x11/src/main.rs'),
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
$events = [];
$observe = static function (
    string $name,
    string $operation,
    string $expect,
    bool $error = false,
    array $files = [],
) use ($ui, &$events): void {
    $start = count($events);
    $events[] = ['event' => 'action', 'value' => $operation];
    if ($files) {
        $events[] = ['event' => 'documents', 'value' => array_map(static fn($value) => hash('sha256', $value), $files)];
    }
    $log = "$ui->dir/documents.jsonl";
    $rows = until(
        static function () use ($log, $start, $ui) {
            if (!is_file($log)) {
                return null;
            }
            $raw = file_get_contents($log);
            file_put_contents("$ui->artifacts/documents.jsonl", $raw);
            if (!str_ends_with($raw, "\n") || substr_count($raw, "\n") <= ($start + 1)) {
                return null;
            }
            $rows = array_map(
                static fn($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                explode("\n", rtrim($raw)),
            );
            return in_array($rows[array_key_last($rows)]['event'], ['result', 'error'], true) ? $rows : null;
        },
        "Document callback: $name",
        15,
    );
    $value = $rows[array_key_last($rows)]['value'];
    $events[] = ['event' => $error ? 'error' : 'result', 'value' => $value];
    $ui->shot($name);
    ensure(
        $events === $rows && ($error ? str_contains($value, $expect) : $value === $expect),
        "Unexpected document callback: $name",
    );
    $ui->visible($name, $expect);
    echo "$name: $expect\n";
};
$select = static function (string $label, string $path, string $name, string $expect) use (
    $ui,
    $title,
    $press,
    $observe,
): void {
    $press($label);
    $ui->focus('Select a file');
    // The last button click leaves the pointer above the Desktop shortcut.
    // Its tooltip can cover the second filename through the entire selection.
    $ui->command('move', 390, 240);
    $ui->shot("$name-dialog");
    if ($path === '') {
        $ui->command('key', 'escape');
    } else {
        $ui->command('key', 'ctrl', 'l');
        $ui->type($path);
        usleep(600000);
        $ui->command('key', 'enter');
        if (is_dir($path)) {
            $samples = [];
            $rows = until(
                static function () use ($ui, $name, &$samples): ?array {
                    $frame = $ui->shot("$name-folder");
                    $items = words($frame);
                    $current = documentRows($items, $name);
                    if (!$current) {
                        // Small punctuation and the file icon can merge with
                        // the name. Re-read the same pixels at double scale.
                        $scaled = "$ui->dir/rows.png";
                        run(['magick', $frame, '-resize', '200%', $scaled]);
                        $items = words($scaled, 6);
                        foreach ($items as $i => $word) {
                            foreach (['x', 'y', 'width', 'height'] as $key) {
                                $items[$i][$key] = intdiv($word[$key], 2);
                            }
                        }
                        $current = documentRows($items, $name);
                    }
                    writeJson("$ui->artifacts/$name-labels.json", $items);
                    $last = $samples ? end($samples) : null;
                    $samples[] = $current;
                    writeJson("$ui->artifacts/$name-rows.json", $samples);
                    return $last === $current ? $current : null;
                },
                "Two stable rows in the GTK dialog: $name",
                12,
            );
            $ui->command('click', ...$rows['bravo']);
            usleep(250000);
            $ui->command('key', 'ctrl', 'a');
            $ui->command('move', 390, 240);
            $selection = [];
            until(
                static function () use ($ui, $name, $rows, &$selection): bool {
                    $file = $ui->shot("$name-selection");
                    [$width, $height] = getimagesize($file);
                    $rgb = output(['magick', $file, '-alpha', 'off', '-depth', '8', 'rgb:-']);
                    $counts = documentHighlights($rgb, $width, $height, $rows);
                    $selection[] = ['sha256' => hash_file('sha256', $file), 'counts' => $counts];
                    writeJson("$ui->artifacts/$name-selection.json", $selection);
                    return documentsSelected($counts);
                },
                "Both rows highlighted in the GTK dialog: $name",
                8,
            );
            $ui->command('key', 'enter');
        }
    }
    usleep(500000);
    $ui->focus($title);
    $files = match ($name) {
        'partial' => ["Surface Alpha\n"],
        'multi', 'retry' => ["Surface Alpha\n", "Surface Bravo\n"],
        default => [],
    };
    $observe($name, strtolower($label), $expect, in_array($name, ['wrong-type', 'limit', 'total'], true), $files);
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
$select('Multiple', $single, 'partial', 'Unexpected selection');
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
$observe('target', 'text', 'does not report', true);
$press('Observe');
$observe('recording', 'observe', 'recording events require', true);
$ui->close();
ensure(
    file_get_contents("$ui->dir/documents.jsonl") === file_get_contents("$ui->artifacts/documents.jsonl"),
    'Unexpected late document callback',
);
echo "Streaming, single, multi-selection, cancellation, limits, retry and desktop limitations passed\n";
