<?php

declare(strict_types=1);

require_once getcwd() . '/tests/display.php';
require_once ROOT . '/tests/process.php';

function sampleProcess(int $pid): array
{
    $stat = file_get_contents("/proc/$pid/stat");
    $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
    $memory = file_get_contents("/proc/$pid/smaps_rollup");
    foreach (['Rss', 'Pss'] as $key) {
        ensure(preg_match("/^$key:\\s+(\\d+) kB$/m", $memory, $m) === 1, 'Missing memory measurement');
        $kib[$key] = (int) $m[1];
    }
    return ['ns' => hrtime(true), 'ticks' => (int) $fields[11] + (int) $fields[12], 'start' => $fields[19]] + $kib;
}

function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    $n = count($values);
    return ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2;
}

[, $target, $block] = $argv;
$blocks = ['1-5', '2-6', '3-6', '4-5'];
if ($block === 'compare') {
    foreach ($blocks as $pair) {
        $sample = readJson("$target/$pair.json");
        $version = substr($pair, -1);
        $fixture ??= $sample->fixture;
        ensure($fixture === $sample->fixture && $sample->block === $pair
            && $sample->sdk === readJson("$target/bench$version.json")->result->sdk, 'Different benchmark inputs');
        foreach (['startupMs', 'reloadMs', 'rssKiB', 'pssKiB', 'idleCpuPercent'] as $field) {
            $values[$field][$version] = [...($values[$field][$version] ?? []), ...$sample->$field];
        }
    }
    foreach ($values as $field => $samples) {
        // Compare medians on the same host. Keep all samples for variability analysis.
        $before = median($samples[5]);
        $after = median($samples[6]);
        $results[$field] = compact('before', 'after') + ['delta' => $after - $before, 'nPerVersion' => count($samples[6])];
        printf("%s: %.3f -> %.3f\n", $field, $before, $after);
    }
    testReport("$target/summary.json", compact('fixture', 'results'));
    exit;
}
ensure(in_array($block, $blocks, true), 'Unknown measurement block');
$version = substr($block, -1);
$sdk = readJson("$target/bench$version.json")->result->sdk;
ensure(trim(output([SDK, '--version'])) === "SurfacePHP 1.0.0-rc.$version", 'Wrong SDK selected');
$hz = (int) output(['getconf', 'CLK_TCK']);
ensure($hz > 0, 'Missing clock rate');
$ui = new TestDisplay("$target/$block");
$ui->env['HOME'] = $ui->dir;
$project = "$ui->dir/Project Ω";
$bundle = "$ui->dir/Export Ω";
output([SDK, 'new', $project], $ui->dir, $ui->env);
$source = <<<'APP'
    <?php
    require getenv('SURFACE_AUTOLOAD');
    $count = new Surface\Signal(0);
    Surface\App::run(fn() => new Surface\Column('root', [
        new Surface\Text('message', 'Revision Alpha'),
        new Surface\Text('count', ['Ready', 'Changed', 'Complete'][$count->get()]),
        new Surface\Button('increment', 'Increment', fn() => $count->value++),
    ], spacing: 12, padding: 24), 'Counter Alpha', 480, 320);
    APP;
$fixture = hash('sha256', $source);
$save = static function (string $word) use ($source, $project): void {
    $text = str_replace('Alpha', $word, $source);
    ensure(file_put_contents("$project/new.tmp", $text) === strlen($text)
        && rename("$project/new.tmp", "$project/app.php"), 'Incomplete source edit');
};
$save('Alpha');
$ui->start([SDK, 'run', $project], 'Counter Alpha', 'watch');
$ui->visible('watch-initial', 'Revision Alpha');
$ui->press('Increment');
$ui->visible('watch-click', 'Changed');
$words = ['Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel', 'India', 'Juliet', 'Kilo'];
foreach ($words as $word) {
    $start = hrtime(true);
    $save($word);
    $ui->waitForWindow("Counter $word");
    $reloadMs[] = (hrtime(true) - $start) / 1e6;
    $ui->focus("Counter $word");
    $ui->visible("watch-$word", "Revision $word", 'Changed');
}
$ui->close();
ensure(substr_count(file_get_contents("$ui->artifacts/watch.log"), 'Source changed; reloading application...') === count($words),
    'Unexpected restart count');
$save('Alpha');
output([SDK, 'build', $project, $bundle], $ui->dir, $ui->env);
removeTree($project);
ensure(hash_file('sha256', "$bundle/app/app.php") === $fixture, 'Changed app');
$runtime = hash_file('sha256', "$bundle/surface.bin");
for ($i = 0; $i < 6; ++$i) {
    $start = hrtime(true);
    $ui->start(["$bundle/surface"], null, "launch-$i");
    $ui->waitForWindow('Counter Alpha');
    $startupMs[] = (hrtime(true) - $start) / 1e6;
    $ui->focus('Counter Alpha');
    $ui->visible("launch-$i", 'Revision Alpha', 'Ready');
    $ui->press('Increment');
    $ui->visible("clicked-$i", 'Changed');
    $pid = $ui->pid();
    ensure(readlink("/proc/$pid/exe") === "$bundle/surface.bin", 'Wrong process');
    $initial = sampleProcess($pid);
    $rssKiB[] = $initial['Rss'];
    $pssKiB[] = $initial['Pss'];
    // Last launch also tracks resident memory over a five-minute idle period.
    $windows = $i === 5 ? 60 : 1;
    for ($j = 0; $j < $windows; ++$j) {
        usleep(5_000_000);
        $end = sampleProcess($ui->pid());
        ensure($initial['start'] === $end['start'], 'Runtime restarted while idle');
        $idle[$i][] = $end;
    }
    $idleCpuPercent[] = 100 * ($end['ticks'] - $initial['ticks']) / $hz / (($end['ns'] - $initial['ns']) / 1e9);
    $ui->press('Increment');
    $ui->visible("awake-$i", 'Complete');
    $ui->close();
}
testReport("$target/$block.json", compact('sdk', 'fixture', 'runtime', 'block', 'hz', 'startupMs', 'reloadMs',
    'rssKiB', 'pssKiB', 'idleCpuPercent', 'idle') + ['host' => php_uname(), 'php' => PHP_VERSION,
    'method' => 'Fresh process, warm OS caches. Wall clock to mapped X11 window. OCR outside timing. CPU percent of one core.']);
