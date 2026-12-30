<?php

declare(strict_types=1);

// Independently read both plots from the small, disposable Android display.
// A raw RGB column at the centre of each bar must match the app's data and
// the producer's measurement. No code from the producer's artifact runs here.
function androidPlotBars(string $rgb, int $origin): array
{
    ensure(strlen($rgb) === 540 * 1200 * 3 && $origin >= 12 && $origin < 400, 'Wrong Android plot frame');
    $bars = [];
    foreach ([76, 204, 332] as $x) {
        $column = (int) round($x * 210 / 160);
        $run = $length = 0;
        for ($y = $origin - 3; $y < $origin + 173; ++$y) {
            $p = ($y * 540 + $column) * 3;
            $green = ord($rgb[$p + 1]);
            $blue = ord($rgb[$p]) < 65 && $green >= 110 && $green <= 145 && ord($rgb[$p + 2]) >= 235;
            $run = $blue ? $run + 1 : 0;
            $length = max($length, $run);
        }
        $bars[] = $length;
    }
    return $bars;
}

function verifyPlotValues(object $chart, object $shapes, array $diff, array $normal, array $custom): void
{
    $pair = static fn($counts, $minimum, $maximum) => is_array($counts) && array_is_list($counts)
        && count($counts) === 2 && array_all($counts, static fn($n) => is_int($n) && $n >= $minimum && $n <= $maximum);
    ensure(is_string($chart->pid) && preg_match('/^[1-9]\d*$/D', $chart->pid) && $chart->pid === $chart->endPid
        && $chart->scale === 210 / 160 && is_int($chart->origin) && $chart->origin >= 12 && $chart->origin < 400
        && $chart->origin === $shapes->origin && $chart->emoji === '😀'
        && $chart->bars === $normal && $chart->custom === $custom && $shapes->bars === $normal
        && is_int($shapes->line) && $shapes->line > 100 && $shapes->line <= 504 * 168
        && is_int($shapes->contrast) && $shapes->contrast > 185 && $shapes->contrast <= 255
        && $pair($shapes->highlight, 5, 485 * 84) && is_string($shapes->text) && str_contains($shapes->text, 'Summary')
        && $pair($diff, 26, 540 * 144), 'Different component or display observations');
    foreach ([[$normal, [42, 168, 84]], [$custom, [168, 84, 42]]] as [$actual, $expected]) {
        ensure(array_keys($actual) === [0, 1, 2] && array_all($actual, static fn($height, $i) =>
            is_int($height) && abs($height - $expected[$i]) <= 2), 'Incorrect Android plot heights');
    }
}

function androidRegion(string $rgb, int $x, int $y, int $width, int $height): string
{
    ensure(strlen($rgb) === 540 * 1200 * 3 && $x >= 0 && $y >= 0 && $width > 0 && $height > 0
        && $x + $width <= 540 && $y + $height <= 1200, 'Invalid component crop');
    $result = '';
    for ($row = $y; $row < $y + $height; ++$row) {
        $result .= substr($rgb, ($row * 540 + $x) * 3, $width * 3);
    }
    return $result;
}

// Pixel coordinates on the fixed 210 dpi display, independent of the
// producer's ImageMagick crops. Read only the original unscaled PNGs.
function verifyComponentPixels(string $plot, string $editor, object $shapes, object $input, array $diff): void
{
    $y = $shapes->origin;
    ensure(is_int($y) && $y >= 12 && $y < 400 && is_int($input->diffTop)
        && $input->diffTop > 420 && $input->diffTop <= 1056, 'Invalid component region');
    $colors = static function (string $rgb): array {
        $blue = $green = 0;
        for ($p = 0, $end = strlen($rgb); $p < $end; $p += 3) {
            $r = ord($rgb[$p]);
            $b = ord($rgb[$p + 2]);
            $blue += (int) ($b > 150 && $b > $r + 65);
            $green += (int) (ord($rgb[$p + 1]) > $r + 30);
        }
        return [$blue, $green];
    };
    $line = $colors(androidRegion($plot, 15, $y + 178, 504, 168))[0];
    $formula = unpack('C*', androidRegion($plot, 220, $y + 357, 99, 74));
    $syntax = $colors(androidRegion($plot, 15, $y + 525, 485, 84));
    $marks = androidRegion($editor, 0, $input->diffTop, 540, 144);
    ensure($line === $shapes->line && max($formula) - min($formula) === $shapes->contrast
        && $syntax === $shapes->highlight
        && [substr_count($marks, hex2bin('dc2626')), substr_count($marks, hex2bin('16a34a'))] === $diff,
        'Different line, formula, syntax or diff pixels');
    ensure(is_string($input->pid) && preg_match('/^[1-9]\d*$/D', $input->pid) && $input->pid === $input->endPid
        && $input->editor === 'Changedalpha' && $input->rich === 'Insertedbravo' && $input->terminal === 'charlie'
        && $input->reset === '' && $input->rewritten === 'After reset' && is_int($input->revision) && $input->revision > 1,
        'Different keyboard, editor or terminal observations');
}

// Reconstruct the first usable input connection for each field from all of
// its samples. Do not use the driver's decision as the source of truth.
function verifyKeyboardTimeline(object $input, array $timeline): void
{
    ensure(array_keys($timeline) === [0, 1, 2], 'Expected three focus timelines');
    $used = [];
    foreach ($timeline as $samples) {
        ensure(is_array($samples) && array_is_list($samples) && $samples !== [] && count($samples) <= 32,
            'Missing or oversized focus timeline');
        foreach ($samples as $i => $ids) {
            ensure(is_array($ids) && array_is_list($ids) && count($ids) <= 32
                && array_all($ids, static fn($id) => is_int($id) && $id >= 0 && $id <= 2147483647), 'Invalid focus sample');
            $ready = count($ids) >= 3 && $ids[0] > 0 && !in_array($ids[0], $used, true)
                && array_all($ids, static fn($id) => $id === $ids[0]);
            ensure($ready === ($i === array_key_last($samples)), 'Premature or late Android input');
        }
        $used[] = $ids[0];
    }
    ensure($input->keyboard === $used, 'Unexpected keyboard connection sequence');
}

function verifyComponentEvents(object $pages, object $input, object $chart): void
{
    ensure($pages->driverSha256 === hash_file('sha256', ROOT . '/tests/android-features.php')
        && $pages->keyboardSha256 === hash_file('sha256', ROOT . '/tests/android-keyboard.php'), 'Different input driver');
    $counts = [
        'editors' => ['term-size' => 1, 'editor' => 1, 'rich' => 1, 'terminal' => 1, 'code-change' => 6,
            'rich-change' => 6, 'focused' => 1, 'term-input' => 7, 'read-code' => 1, 'read-rich' => 1,
            'reset' => 1, 'rewritten' => 1],
        'plots' => ['term-size' => 1, 'emoji' => 1],
    ];
    foreach ($counts as $name => $page) {
        $events = (array) $pages->$name->events;
        ensure($pages->$name->status === 'PASS' && count($events) === count($page), "Incomplete component page: $name");
        foreach ($page as $key => $count) {
            $rows = $events[$key];
            ensure(is_array($rows) && array_is_list($rows) && count($rows) === $count
                && array_all($rows, static fn($item) => is_array($item) && array_keys($item) === [0, 1] && $item[1] === null),
                "Wrong or failed callbacks: $key");
            $answers[$name][$key] = array_column($rows, 0);
        }
        $size = $answers[$name]['term-size'][0];
        ensure(is_int($size->cols) && $size->cols > 10 && is_int($size->rows) && $size->rows >= 3, 'Missing terminal size');
    }
    $editor = $answers['editors'];
    $text = static function (object $doc): string {
        ensure($doc->type === 'doc' && count($doc->content) === 1 && $doc->content[0]->type === 'paragraph'
            && count($doc->content[0]->content) === 1 && $doc->content[0]->content[0]->type === 'text', 'Wrong rich content');
        return $doc->content[0]->content[0]->text;
    };
    $revision = 0;
    foreach ($editor['rich-change'] as $i => $row) {
        $next = $row->change->revision;
        ensure(is_int($next) && $next > $revision && $editor['code-change'][$i]->value === 'Changed' . substr('alpha', 0, $i),
            'Out-of-order editor callbacks');
        $revision = $next;
    }
    ensure($revision === $input->revision && $editor['editor'] === ['Changed'] && $editor['read-code'] === [$input->editor]
        && $text($editor['rich'][0]) === 'Inserted' && $text($editor['read-rich'][0]) === $input->rich
        && $editor['focused'] === [null] && trim($editor['terminal'][0]) === 'Written'
        && array_column($editor['term-input'], 'data') === str_split($input->terminal)
        && trim($editor['reset'][0]) === $input->reset && trim($editor['rewritten'][0]) === $input->rewritten
        && $answers['plots']['emoji'][0]->emoji === $chart->emoji, 'Component readback differs from app events');
}

function verifyPlotSession(object $profile, object $session, object $apk, string $runtime): void
{
    $base = '/home/runner/work/surface/surface';
    $cli = $profile->tests->install->commands[1]->argv[0];
    $apps = dirname($cli, 2) . '/android-plugins';
    $provider = "$apps-provider.apk";
    $profileCase = $profile->tests->{'profile/android-plugins-features'};
    $names = PROFILE_NSH;
    sort($names, SORT_STRING);
    $versions = readJson(__DIR__ . '/component-versions.json')->plugins;
    foreach ($names as $name) {
        $packages["surfacephp/$name"] = $versions->$name;
    }
    $php = '/usr/bin/php8.5';
    $expected = ['bash', "$base/tests/loopback-only.sh", 'bash', "$base/tests/run-android-emulator.sh",
        'suite', $php, "$base/tests/android-native-suite.php", $apps, "$base/observations/profiles/profiles/android-plugins-features",
        '--provider', $provider, '--case', 'features'];
    ensure($profileCase->level === 'emulator' && $profileCase->packages === $names && count($names) === 10
        && preg_match('~^/tmp/surface-acceptance-[a-f0-9]{24}/android-plugins$~D', $apps)
        && $cli === dirname($apps) . '/Установка SDK/surface'
        && array_column($profileCase->commands, 'argv') === [$expected] && $session->host === $profile->host
        && str_starts_with($session->device, 'google/sdk_gphone64_x86_64/emu64xa:15/')
        && rcHash($session->providerSha256) && $session->providerSha256 === $profileCase->inputs->$provider
        && array_keys((array) $session->cases) === ['features'], 'Wrong Android component session');
    ensure($apk->status === 'PASS' && $apk->id === 'dev.surfacephp.features' && $apk->versionName === $profile->version
        && $apk->versionCode === androidVersionCode($profile->version) && $apk->compressedRuntimeSha256 === $runtime
        && rcHash($apk->apkSha256) && is_int($apk->dexCount) && $apk->dexCount > 0
        && $apk->entrySha256 === hash_file('sha256', ROOT . '/tests/runtime/android-features/app.php')
        && $apk->native === [] && rcExactMap($apk->registry, []) && rcExactMap($apk->packages, $packages),
        'Different Android component application');
    $case = $session->cases->features;
    rcInstalledCase($case, $apk);
    $prefix = 'android-plugins-features/features';
    ensure($case->command === [$php, "$base/tests/android-features.php", "$apps/features.apk", $provider]
        && $case->testSha256 === hash_file('sha256', ROOT . '/tests/android-features.php')
        && $case->logSha256 === $profileCase->evidence->{"$prefix/test.log"}
        && $profileCase->evidence->{"$prefix/crashes.txt"} === hash('sha256', ''), 'Wrong component driver or crash');
}

function androidPlotProof(HostedBuild $build, string $root, object $producer, object $profile, string $runtime): array
{
    $name = "android-plots-{$producer->job->run_attempt}";
    [$proof, $folder] = secondaryInput($build, 'profiles', 'public-kit (android-plugins)', $name, $root);
    ensure($proof->job == $producer->job, 'Different Android component jobs');
    $expected = ['android-plugins-build.json' => $profile->tests->{'profile/android-plugins-build'}->manifestSha256];
    $inputs = $profile->tests->{'profile/android-plugins-features'}->evidence;
    foreach (['results.json', 'features/plots.png', 'features/custom.png', 'features/custom.json', 'features/editors.png', 'features/input.json',
        'features/shapes.json', 'features/diff.json', 'features/focus-0.json', 'features/focus-1.json', 'features/focus-2.json',
        'features/component-events.json'] as $path) {
        $key = "android-plugins-features/$path";
        $expected[$key] = $inputs->$key;
    }
    ensure(rcExactMap($proof->files, $expected), 'Different Android plot files');
    return compact('proof') + verifyAndroidComponents($folder, $profile, $runtime);
}

function verifyAndroidComponents(string $folder, object $profile, string $runtime): array
{
    $dir = "$folder/android-plugins-features";
    $apk = readJson("$folder/android-plugins-build.json")->features;
    $session = readJson("$dir/results.json");
    verifyPlotSession($profile, $session, $apk, $runtime);
    $chart = readJson("$dir/features/custom.json");
    $shapes = readJson("$dir/features/shapes.json");
    $diff = readJson("$dir/features/diff.json");
    $input = readJson("$dir/features/input.json");
    $focus = array_map(static fn($n) => readJson("$dir/features/focus-$n.json"), [0, 1, 2]);
    verifyKeyboardTimeline($input, $focus);
    $events = readJson("$dir/features/component-events.json");
    verifyComponentEvents($events, $input, $chart);
    foreach (['plots', 'custom', 'editors'] as $frame) {
        $file = "$dir/features/$frame.png";
        [$width, $height, $type] = getimagesize($file);
        ensure($width === 540 && $height === 1200 && $type === IMAGETYPE_PNG, 'Wrong plot screenshot size');
        $rgb[$frame] = output(['convert', $file, '-depth', '8', 'rgb:-'], env: ['PATH' => '/usr/bin:/bin', 'MAGICK_THREAD_LIMIT' => '1']);
        if ($frame !== 'editors') {
            $bars[$frame] = androidPlotBars($rgb[$frame], $chart->origin);
        }
    }
    verifyPlotValues($chart, $shapes, $diff, $bars['plots'], $bars['custom']);
    verifyComponentPixels($rgb['plots'], $rgb['editors'], $shapes, $input, $diff);
    echo 'Android plot pixels: ', json_encode($bars, JSON_THROW_ON_ERROR), "\n";
    return compact('apk', 'chart', 'shapes', 'diff', 'bars', 'input', 'focus', 'events');
}
