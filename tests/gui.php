<?php

declare(strict_types=1);

require __DIR__ . '/display.php';

function sizing(TestDisplay $ui): void
{
    $measure = function (string $label) use ($ui) {
        $path = $ui->shot("sizing-$label");
        $width = getimagesize($path)[0];
        $pixels = output(['magick', $path, '-depth', '8', 'rgb:-']);
        $boxes = [];
        foreach (['fb2c36', '2b7fff', '00c950'] as $color) {
            $rgb = hex2bin($color);
            $left = $width;
            $right = -1;
            $top = PHP_INT_MAX;
            $offset = 0;
            while (($i = strpos($pixels, $rgb, $offset)) !== false) {
                $offset = $i + 1;
                if (($i % 3) !== 0) {
                    continue;
                }
                $point = intdiv($i, 3);
                $left = min($left, $point % $width);
                $right = max($right, $point % $width);
                $bottom = intdiv($point, $width);
                $top = min($top, $bottom);
            }
            if ($right < 0) {
                return null;
            }
            $boxes[] = [$left, $top, $right - $left + 1, $bottom - $top + 1];
        }
        return $boxes;
    };
    [$button, $field, $fill] = until(fn() => $measure('before'), 'Control colors');
    ensure(array_slice($button, 2) === [96, 48] && array_slice($field, 2) === [160, 48], 'Initial control dimensions');
    $ui->command('click', $button[0] + 48, $button[1] + 24);
    $field[0] += 96;
    $fill[0] += 96;
    $fill[2] -= 96;
    $button[2] = 192;
    $expected = [$button, $field, $fill];
    until(fn() => $measure('after') === $expected, 'Flex resize');
    $ui->command('click', $field[0] + 30, $field[1] + 24);
    $ui->type('surface');
    $below = fn($r) => strtolower($r['text']) === 'surface' && ($r['y'] - ($r['height'] / 2)) > ($field[1] + 48);
    until(
        fn() => array_any($ui->rows('sizing-input'), $below) || array_any($ui->lightText('sizing-input'), $below),
        'Input echo',
    );
    ensure($measure('typed') === $expected, 'Typing changed layout');
}

function gpu(TestDisplay $ui): void
{
    $check = function (string $name, array $colors) use ($ui) {
        $image = $ui->shot("gpu-$name");
        foreach ($colors as $i => $expected) {
            $pixel = output([
                'magick',
                $image,
                '-crop',
                '1x1+100+' . (56 + (76 * $i)),
                '+repage',
                '-depth',
                '8',
                'rgb:-',
            ]);
            foreach ($expected as $channel => $value) {
                if (abs((ord($pixel[$channel]) / 255) - $value) >= .12) {
                    return false;
                }
            }
        }
        return true;
    };
    $red = [1, 0, 0];
    $green = [0, 1, 0];
    $blue = [0, 0, 1];
    until(fn() => $check('initial', [$red, $red, $blue]), 'Initial GPU frame');
    $ui->press('Change');
    until(fn() => $check('props', [$green, $red, $blue]), 'GPU props');
    $ui->visible('gpu-event', 'drawn 1');
    $ui->press('Animate');
    until(fn() => $check('animated', [$green, $green, [1, 0, 1]]), 'GPU animation');
}

function reportRows(string $path): array
{
    $rows = [];
    foreach (is_file($path) ? file($path) : [] as $line) {
        if (str_ends_with($line, "\n")) {
            $rows[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
    }
    return $rows;
}

function pluginUI(TestDisplay $ui, string $report): void
{
    $initial = [
        'editor',
        'rich',
        'terminal',
        'thread',
        'push',
        'speech',
        'photos',
        'picker',
        'recognize',
        'recent',
        'register',
    ];
    until(fn() => !array_diff($initial, array_column(reportRows($report), 0)), 'Plugin responses');
    until(function () use ($ui) {
        $image = $ui->shot('plugins');
        $width = getimagesize($image)[0];
        $pixels = output(['magick', $image, '-depth', '8', 'rgb:-']);
        $region = function ($x, $y, $w, $h) use ($pixels, $width) {
            $bytes = '';
            for ($i = 0; $i < $h; ++$i) {
                $bytes .= substr($pixels, 3 * ((($y + $i) * $width) + $x), 3 * $w);
            }
            return $bytes;
        };
        $bars = array_map(fn($x) => substr_count($region($x, 324, 1, 128), hex2bin('2b7fff')), [76, 204, 332]);
        $blue = fn($area) => array_any(
            str_split($area, 3),
            fn($rgb) => ord($rgb[2]) > 150 && ord($rgb[2]) > (ord($rgb[0]) + 65),
        );
        $formula = unpack('C*', $region(570, 12, 70, 44));
        $syntax = $region(425, 116, 180, 34);
        return (
            $bars === [32, 128, 64]
            && $blue($region(12, 458, 384, 132))
            && (max($formula) - min($formula)) > 200
            && $blue($syntax)
            && array_any(str_split($syntax, 3), fn($rgb) => ord($rgb[1]) > (ord($rgb[0]) + 30))
        );
    }, 'Chart bars, line, formula and syntax highlighting');
    $ui->command('click', 420, 231);
    until(fn() => in_array('emoji', array_column(reportRows($report), 0), true), 'Emoji click');
    foreach (reportRows($report) as [$name, $value, $error]) {
        if (!in_array($name, [...$initial, 'emoji'], true)) {
            continue;
        }
        ensure(
            in_array($name, ['recent', 'register'], true) ? (bool) $error : $error === null,
            "$name: " . json_encode($error),
        );
        $values[$name] = $value;
    }
    ensure(
        $values['editor'] === 'Changed'
        && $values['rich']['content'][0]['content'][0]['text'] === 'Inserted'
        && rtrim($values['terminal']) === 'Written'
        && $values['emoji']['emoji'] === '😀',
        'UI plugin response',
    );
    ensure(
        $values['thread'] == ['banner' => true, 'list' => false, 'sound' => true, 'badge' => false]
        && $values['push'] === false
        && $values['speech'] === false
        && $values['photos'] === 'unavailable'
        && $values['picker'] === false
        && $values['recognize'] == ['type' => 'end', 'error' => 'unavailable'],
        'Platform capabilities',
    );
}

function standalonePlugins(TestDisplay $ui, string $report): void
{
    $project = "$ui->dir/Plugins";
    $bundle = "$ui->dir/Bundle";
    $packages = [
        'editor',
        'rich-editor',
        'terminal',
        'charts',
        'math',
        'syntax-highlight',
        'emoji-picker',
        'push',
        'speech',
        'photos',
    ];
    $ui->env = array_intersect_key($ui->env, array_flip([
        'PATH',
        'LANG',
        'XAUTHORITY',
        'DISPLAY',
        'GDK_BACKEND',
        'XDG_CACHE_HOME',
        'XDG_DATA_HOME',
        'SURFACE_TEST_DISPLAY',
        'SURFACE_DATA_DIR',
        'SURFACE_LOCAL_RELEASE',
        'TESSDATA_PREFIX',
    ])) + ['HOME' => $ui->dir, 'TMPDIR' => $ui->dir, 'SURFACE_TEST_PLUGIN_BUNDLE' => '1', 'COMPOSER_DISABLE_NETWORK' => '1'];
    output([SDK, 'new', $project], $ui->dir, $ui->env);
    output([SDK, 'plugin', 'add', ...$packages], $project, $ui->env);
    copy(__DIR__ . '/runtime/plugin-ui/app.php', "$project/app.php");
    output([SDK, 'build', $project, $bundle], $ui->dir, $ui->env);
    removeTree($project);
    $manifest = readJson("$bundle/app/vendor/composer/installed.json");
    ensure(count($manifest->packages) === 10 && !glob("$bundle/lib/plugins/*"), 'Incorrect feature bundle');
    writeJson("$ui->artifacts/inputs.json", [
        'packages' => array_column($manifest->packages, 'version', 'name'),
        'runtime' => hash_file('sha256', "$bundle/surface.bin"),
        'app' => hash_file('sha256', "$bundle/app/app.php"),
        'test' => hash_file('sha256', __FILE__),
    ]);
    $ui->start(["$bundle/surface"], 'Plugin probe');
    pluginUI($ui, $report);
    foreach ([[160, 24, 'alpha'], [160, 125, 'bravo'], [110, 234, 'charlie']] as [$x, $y, $word]) {
        $ui->command('click', $x, $y);
        $ui->type($word);
    }
    $shot = $ui->shot('typed');
    $diff = output(['magick', $shot, '-crop', '384x20+12+596', '+repage', '-depth', '8', 'rgb:-']);
    ensure(
        substr_count($diff, hex2bin('dc2626')) >= 40 && substr_count($diff, hex2bin('16a34a')) >= 40,
        'Missing removed and added spans',
    );
    $caption = "$ui->dir/caption.png";
    run(['magick', $shot, '-crop', '180x38+402+590', '+repage', '-resize', '300%', $caption]);
    ensure(str_contains(textOf(words($caption, 7)), 'Summary'), 'Markdown did not render');
    $ui->command('click', 450, 652);
    $keys = [
        'access',
        'missing',
        'picked',
        'thumbnail',
        'limited',
        'next-photo',
        'deselect',
        'token',
        'next-push',
        'close',
        'completion',
        'global',
        'custom',
        'cleared',
        'term-input',
        'code-input',
        'rich-input',
        'code-change',
        'rich-change',
        'reset',
        'rewritten',
    ];
    until(
        fn() => !array_diff($keys, array_column(reportRows($report), 0)),
        'Plugin input and additional responses',
        15,
    );
    $ui->shot('inspected');
    $ui->close();
    $values = $errors = [];
    foreach (reportRows($report) as [$name, $value, $error]) {
        $values[$name][] = $value;
        if ($error !== null) {
            $errors[$name] = $error;
        }
    }
    foreach (['missing', 'picked', 'thumbnail', 'limited', 'next-photo', 'next-push', 'close', 'completion'] as $key) {
        ensure(isset($errors[$key]) && $errors[$key] !== '', "Missing error: $key");
    }
    $registrations = $values['token'];
    ensure($values['access'] === ['unavailable'] && $registrations === [null], 'Unexpected provider');
    ensure(
        !isset($errors['deselect']) && $values['deselect'] === [null] && !isset($values['selection']),
        'Embedded picker must mount without producing a selection on Linux',
    );
    ensure(
        $values['global'] == [['banner' => false, 'list' => true, 'sound' => false, 'badge' => true]]
        && $values['custom'] == [['banner' => true, 'list' => true, 'sound' => false, 'badge' => false]]
        && $values['cleared'] === $values['global'],
        'Thread did not revert to global presentation',
    );
    ensure(
        $values['code-input'] === ['Changedalpha']
        && $values['rich-input'][0]['content'][0]['content'][0]['text'] === 'Insertedbravo'
        && end($values['code-change'])['value'] === 'Changedalpha'
        && end($values['rich-change'])['change']['revision'] > 1,
        'Typed text or change handler mismatch',
    );
    ensure(
        implode('', array_column($values['term-input'], 'data')) === 'charlie'
        && trim($values['reset'][0]) === ''
        && rtrim($values['rewritten'][0]) === 'After reset',
        'Terminal input or reset mismatch',
    );
    echo "Standalone NSH: ten packages, rendering, real keyboard events, reset, callbacks and provider errors passed\n";
}

function reloadUI(TestDisplay $ui): void
{
    $project = "$ui->dir/reload";
    mkdir($project);
    $source = <<<'APP'
        <?php
        require getenv('SURFACE_AUTOLOAD');
        $count = new Surface\Signal(0);
        Surface\App::run(fn () => new Surface\Column('root', [
            new Surface\Text('hello', 'Reload one'),
            new Surface\Text('count', 'Count: '.$count->get()),
            new Surface\Button('increment', 'Increment', fn () => $count->value++),
        ], padding: 24), 'Surface Reload', 480, 320);
        APP;
    file_put_contents("$project/app.php", $source);
    $ui->start([SDK, 'run', $project], 'Surface Reload');
    $ui->visible('reload-one', 'Reload one');
    $ui->press('Increment');
    $ui->visible('reload-count', 'Count: 1');
    file_put_contents(
        "$project/app.php",
        str_replace(
            ['Reload one', '$count = new'],
            ['Reload two', "\ntouch(__DIR__.'/reloaded.tmp');\n\$count = new"],
            $source,
        ),
    );
    until(fn() => is_file("$project/reloaded.tmp"), 'Reloaded process');
    $ui->focus('Surface Reload');
    $ui->visible('reload-two', 'Reload two');
    $ui->visible('reload-restored', 'Count: 1');
}

$ui = new TestDisplay($argv[1] ?? ROOT . '/.surface/gui-test');
$runtime = getenv('SURFACE_RUNTIME');
$launch = function (string $entry, ?string $title) use ($runtime, $ui) {
    $path = ROOT . "/$entry";
    $ui->start($runtime ? [$runtime, $path] : [SDK, 'run', dirname($path)], $title);
};
if (getenv('SURFACE_CONTRACTS_ONLY') === '1' || getenv('SURFACE_PLUGINS_ONLY') === '1') {
    $contracts = getenv('SURFACE_CONTRACTS_ONLY') === '1';
    $ui->env['SURFACE_DATA_DIR'] = $ui->artifacts;
    $report = $ui->artifacts . ($contracts ? '/contracts.jsonl' : '/results.jsonl');
    if (is_file($report)) {
        unlink($report);
    }
    if ($contracts) {
        $ui->env['SURFACE_CATALOG'] = "$ui->dir/catalog.json";
        file_put_contents($ui->env['SURFACE_CATALOG'], output([$runtime ?: SDK, '--nsh-api']));
        $launch('tests/runtime/native-contract/app.php', null);
        until(fn() => in_array(['complete', true, null], reportRows($report), true), 'Native contracts', 40);
        $rows = reportRows($report);
        foreach ($rows as $row) {
            ensure((bool) $row[1], json_encode($row));
        }
        echo (count($rows) - 1) . " native checks passed\n";
    } elseif (getenv('SURFACE_TEST_PLUGIN_BUNDLE') === '1') {
        standalonePlugins($ui, $report);
    } else {
        $launch('tests/runtime/plugin-ui/app.php', 'Plugin probe');
        pluginUI($ui, $report);
    }
} elseif (getenv('SURFACE_SIZING_ONLY') === '1') {
    $launch('tests/runtime/control-sizing/app.php', 'Control sizing');
    sizing($ui);
} elseif (getenv('SURFACE_GPU_ONLY') === '1') {
    $launch('tests/runtime/gpu/app.php', 'Surface GPU Probe');
    gpu($ui);
} elseif (getenv('SURFACE_RELOAD_ONLY') === '1') {
    reloadUI($ui);
} elseif (getenv('SURFACE_FINANCE_ONLY') === '1') {
    $launch('examples/finance/app.php', 'Ledger / SurfacePHP');
    $ui->focus('Ledger / SurfacePHP', [980, 720]);
    $ui->press('Description');
    $ui->type('Groceries');
    [$x, $y] = $ui->point('Amount');
    $ui->command('click', $x, $y);
    $ui->type('25');
    // Read the light primary button separately from the dark surrounding form.
    $button = "$ui->dir/submit.png";
    $top = $y + 88;
    run(['magick', $ui->shot('filled'), '-crop', "235x32+50+$top", '+repage', '-resize', '300%', $button]);
    ensure(str_contains(textOf(words($button, 7)), 'Add transaction'), 'Missing submit button');
    $ui->command('click', 160, $top + 16);
    $ledger = "$ui->dir/data/surface-finance/transactions.json";
    $items = until(fn() => is_file($ledger) ? readJson($ledger) : null, 'Transaction');
    ensure($items[0]->description === 'Groceries' && $items[0]->cents === 2500, 'Wrong transaction');
    $ui->press('Delete');
    until(fn() => readJson($ledger) === [], 'Transaction removal');
    $ui->shot('finance-deleted');
} else {
    $launch('examples/todo/app.php', 'Surface Todo');
    $ui->press('Add', -100);
    $ui->type('surface test');
    $ui->press('Add');
    $storage = "$ui->dir/data/surface-todo/tasks.json";
    $tasks = until(fn() => is_file($storage) ? (array) readJson($storage) : null, 'Task storage');
    $key = array_key_first($tasks);
    ensure((array) $tasks[$key] == ['title' => 'surface test', 'done' => false], 'Wrong task');
    $ui->visible('added', 'Delete');
    [$x, $y] = $ui->point('test');
    $ui->command('click', max(30, $x - 70), $y);
    until(fn() => ((array) readJson($storage))[$key]->done === true, 'Task completion');
    $ui->press('Delete');
    until(fn() => readJson($storage) === [], 'Task removal');
    $ui->shot('deleted');
    $launch('examples/controls/app.php', 'SurfacePHP');
    $ui->press('settings');
    ensure(str_contains($ui->visible('controls-settings', '35%'), 'Settings'), 'Settings page');
    $width = getimagesize("$ui->artifacts/controls-settings.png")[0] - 48;
    $ui->command('drag', 24 + round($width * .35), $ui->point('35%')[1] + 32, 24 + round($width * .8));
    until(fn() => preg_match('/(\d+)%/', textOf($ui->rows('controls-slider')), $m) && $m[1] > 65, 'Slider drag');
    $ui->press('Back');
    $ui->visible('controls-back', 'Controls', 'Open');
    if ($runtime) {
        $launch('examples/nsh.php', 'Surface NSH');
        foreach ([
            ['Native',   'Pressed: 1'],
            ['Native',   'Pressed: 2'],
            ['Platform', 'linux'],
        ] as [$button, $label]) {
            $ui->press($button);
            $ui->visible("nsh-$button", $label);
        }
        $ui->press('Measure');
        until(
            function () use ($ui) {
                // The threshold can turn "Button" into "Butten". Retry the same frame without it.
                $width = '/Button width:\s*[1-9]\d* pt/';
                return (
                    preg_match($width, textOf($ui->rows('nsh-measure')))
                    || preg_match($width, textOf(words("$ui->artifacts/nsh-measure.png")))
                );
            },
            'Button measurement',
        );
        $ui->press('Rendered');
        $ui->visible('nsh-renderer', 'Rendered 1');
        $launch('examples/nsh-editor.php', 'Surface Editor');
        $ui->press('Replace');
        $ui->visible('editor-updated', 'Editor updated');
        $ui->press('Read');
        $ui->visible('editor-read', 'Read: Updated from PHP');
        $launch('examples/nsh-native.php', 'Surface Native');
        $ui->press('Create');
        $ui->visible('native-class', 'Native class count: 1');
        $ui->press('Animate');
        $ui->visible('native-animation', 'Animation done');
        $ui->press('Play');
        until(fn() => str_contains(output([
            'tesseract',
            $ui->shot('native-motion'),
            'stdout',
        ]), 'Motion done'), 'Motion playback');
    }
}
echo "GUI interaction tests passed\n";
