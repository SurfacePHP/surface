<?php

declare(strict_types=1);

// SURFACE_SDK=/absolute/path/to/surface php tests/linux-metrics.php NEW_DIR [SAMPLES]
require __DIR__ . '/display.php';

function footprint(int $pid): array
{
    $modules = [];
    $memory = [];
    $module = 'anonymous';
    $maps = new SplFileObject("/proc/$pid/smaps");
    $maps->setFlags(SplFileObject::DROP_NEW_LINE | SplFileObject::SKIP_EMPTY);
    foreach ($maps as $line) {
        if (!is_string($line)) {
            continue;
        }
        if (preg_match('/^[0-9a-f]+-[0-9a-f]+\s/', $line)) {
            $name = preg_split('/\s+/', $line, 6)[5] ?? '';
            $module = $name === '' ? 'anonymous' : basename($name);
        } elseif (preg_match('/^(Rss|Pss|Private_Clean|Private_Dirty|Anonymous):\s+(\d+) kB/', $line, $match)) {
            [, $key, $amount] = $match;
            $memory[$key] = ($memory[$key] ?? 0) + (int) $amount;
            if ($key === 'Rss') {
                $modules[$module] = ($modules[$module] ?? 0) + (int) $amount;
            }
        }
    }
    arsort($modules);
    ensure(($memory['Pss'] ?? 0) > 0, 'Missing process memory counters');
    return [
        'rssKiB' => $memory['Rss'],
        'pssKiB' => $memory['Pss'],
        'privateKiB' => $memory['Private_Clean'] + $memory['Private_Dirty'],
        'anonymousKiB' => $memory['Anonymous'],
        'threads' => count(glob("/proc/$pid/task/[0-9]*")),
        'topRssKiB' => array_slice($modules, 0, 15, true),
    ];
}

function cpuTicks(int $pid): int
{
    $stat = file_get_contents("/proc/$pid/stat");
    $parts = explode(' ', substr($stat, strrpos($stat, ')') + 2));
    return (int) $parts[11] + (int) $parts[12];
}

function treeBytes(string $path): int
{
    $bytes = 0;
    foreach (filesIn($path) as $file) {
        $bytes += filesize($file);
    }
    return $bytes;
}

function counterText(TestDisplay $ui, string $name, string $pattern): void
{
    until(
        static function () use ($ui, $name, $pattern) {
            $image = $ui->shot($name);
            $crop = "$ui->dir/crop.png";
            run(['magick', $image, '-crop', '300x75+8+4', '+repage', '-resize', '300%', '-negate', $crop]);
            return preg_match($pattern, output(['tesseract', $crop, 'stdout', '--psm', '6'])) === 1;
        },
        $name,
        15,
    );
}

$count = (int) ($argv[2] ?? 3);
ensure(
    PHP_OS_FAMILY === 'Linux' && SDK && $count >= 1 && $count <= 10 && isset($argv[1]) && !file_exists($argv[1]),
    'Expected a new directory and 1–10 launches',
);
$ui = new TestDisplay($argv[1]);
$ui->env['HOME'] = $ui->dir;
$ui->env['COMPOSER_DISABLE_NETWORK'] = '1';
unset($ui->env['SURFACE_SOURCE_ROOT'], $ui->env['SURFACE_PLUGIN_CACHE']);
$app = "$ui->dir/Тест App";
$bundle = "$ui->dir/Автономное приложение";
$title = 'My Surface App';
$hz = (int) output(['getconf', 'CLK_TCK']);
$sdkRoot = dirname(SDK);
$report = [
    'version' => trim(output([SDK, '--version'])),
    'host' => php_uname('s') . ' ' . php_uname('r'),
    'display' => getenv('SURFACE_TEST_XVFB') ? 'Xvfb' : 'Xwayland',
    'limits' => json_decode(getenv('V1_RESOURCES') ?: 'null', true),
    'env' => array_intersect_key($ui->env, array_flip([
        'GDK_BACKEND',
        'GDK_DISABLE',
        'GSK_RENDERER',
        'LIBGL_ALWAYS_SOFTWARE',
        'SURFACE_DISABLE_GPU',
        'SURFACE_WATCH_POLL',
        'SURFACE_FULL_RUNTIME',
        'VK_DRIVER_FILES',
        'VK_ICD_FILENAMES',
        'DRI_PRIME',
        'VK_LOADER_DRIVERS_SELECT',
        'VK_LOADER_DRIVERS_DISABLE',
        '__NV_PRIME_RENDER_OFFLOAD',
    ])),
    'script' => hash_file('sha256', __FILE__),
    'displayScript' => hash_file('sha256', __DIR__ . '/display.php'),
    'sdk' => hash_file('sha256', "$sdkRoot/surface.bin"),
    'watcher' => hash_file('sha256', "$sdkRoot/watch-project.php"),
    'watchHelper' => is_executable("$sdkRoot/surface-watch") ? hash_file('sha256', "$sdkRoot/surface-watch") : null,
    'clockHz' => $hz,
    'idleSeconds' => 5,
];
foreach ([
    'surface.bin',
    'surface-native.bin',
    'surface-core.bin',
    'surface-web.bin',
    'php.bin',
    'lib/libphp.so',
] as $name) {
    $report['runtimeBytes'][$name] = filesize("$sdkRoot/$name");
}
$report['sdkRuntimeBytes'] = array_sum($report['runtimeBytes']);
echo output([SDK, 'new', $app], env: $ui->env);
$report['template'] = hash_file('sha256', "$app/app.php");
ensure(str_contains(output([SDK, 'check', $app], env: $ui->env), 'Count: 2'), 'Check counter');
echo output([SDK, 'build', $app, $bundle], env: $ui->env);
ensure(str_contains(output(["$bundle/surface", '--check'], env: $ui->env), 'Count: 2'), 'Standalone check');
$report['standalone'] = hash_file('sha256', "$bundle/surface.bin");
$report['bundleBytes'] = treeBytes($bundle);
$report['editToPhpMs'] = [];
$ui->start([SDK, 'run', $app], $title);
counterText($ui, 'before', '/Count:\s*0\b/');
$ui->press('Increment');
counterText($ui, 'after', '/Count:\s*1\b/');
$file = "$app/app.php";
$template = file_get_contents($file);
for ($i = 0; $i < $count; ++$i) {
    $marker = "reloaded-$i";
    $word = ['first', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh', 'eighth', 'ninth', 'tenth'][$i];
    $edit = str_replace('Hello, SurfacePHP!', "Reloaded $word", $template);
    $edit = str_replace('$count = new', 'touch(dirname(__DIR__)."/' . $marker . '");' . "\n" . '$count = new', $edit);
    $start = hrtime(true);
    if (($i % 2) === 0) {
        file_put_contents($file, $edit);
    } else {
        file_put_contents("$file.tmp", $edit);
        rename("$file.tmp", $file);
    }
    until(fn() => is_file("$ui->dir/$marker"), "Live reload $i", 30, 10_000);
    $report['editToPhpMs'][] = (hrtime(true) - $start) / 1e6;
    $ui->focus($title);
    counterText($ui, $marker, "/Reloaded\\s+$word\\b/");
    counterText($ui, "preserved-$i", '/Count:\s*1\b/');
}
$ui->stop();
removeTree($app);
for ($i = 0; $i < $count; ++$i) {
    $start = hrtime(true);
    $ui->start(["$bundle/surface"], null, 'standalone');
    $ui->waitForWindow($title);
    $ms = (hrtime(true) - $start) / 1e6;
    $ui->focus($title);
    counterText($ui, "launch-$i", '/Count:\s*0\b/');
    $ui->press('Increment');
    counterText($ui, "increment-$i", '/Count:\s*1\b/');
    $pid = $ui->pid();
    $ticks = cpuTicks($pid);
    $start = hrtime(true);
    sleep($report['idleSeconds']);
    $cpu = ((cpuTicks($pid) - $ticks) * 1e11) / ($hz * (hrtime(true) - $start));
    $report['samples'][] = ['windowMappedMs' => $ms, 'idleCpuPct' => $cpu] + footprint($pid);
    $ui->close();
}
foreach ([
    'windowMappedMs',
    'idleCpuPct',
    'rssKiB',
    'pssKiB',
    'privateKiB',
    'anonymousKiB',
    'threads',
    'editToPhpMs',
] as $field) {
    $values = $report[$field] ?? array_column($report['samples'], $field);
    sort($values);
    $report['median'][$field] = ($values[intdiv($count, 2)] + $values[intdiv($count - 1, 2)]) / 2;
}
// Keep the extra file copies outside the GUI timing windows. Launch the
// local HTTP probe only after removing the original website.
$web = "$ui->dir/Web example";
$export = "$ui->dir/Web export";
directory($web);
file_put_contents("$web/index.php", '<?php echo "Surface Web metrics";');
echo output([SDK, 'init', '--web', $web], env: $ui->env);
echo output([SDK, 'build', $web, $export], env: $ui->env);
removeTree($web);
echo output(["$export/surface", '--check'], env: $ui->env);
$report['webBundleBytes'] = treeBytes($export);
$report['webIncludesEmbed'] = is_file("$export/lib/libphp.so");
ensure($report['webIncludesEmbed'] !== is_file("$sdkRoot/web-cli-only"), 'Unexpected Web library selection');
file_put_contents("$ui->artifacts/metrics.json", json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
echo json_encode($report['median']), "\n";
