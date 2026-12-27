<?php

declare(strict_types=1);

require_once __DIR__ . '/ocr.php';

function android(string $package, string $dir, string $serial = 'emulator-5560', string $port = '5038'): void
{
    if ($evidence = getenv('SURFACE_ANDROID_TEST_ARTIFACTS')) {
        ensure($serial === 'emulator-5560' && $port === '5038', 'Expected private emulator');
        $dir = $evidence;
    }
    define('PACKAGE', $package);
    define('ACTIVITY', "$package/dev.surfacephp.app.SurfaceActivity");
    define('ARTIFACTS', $dir);
    define('ADB', ['adb', '-P', $port, '-s', $serial]);
    directory($dir);
}

function androidArgs(string $package, string $folder, string $port = '5038'): array
{
    $args = options(['serial', 'port', 'package', 'artifacts', 'apk'], ['reset-data', 'lifecycle']);
    android(
        $args['package'] ?? $package,
        $args['artifacts'] ?? ROOT . "/.surface/android/$folder",
        $args['serial'],
        $args['port'] ?? $port,
    );
    ensure(trim(adb('get-state')) === 'device', 'ADB device offline');
    adb('install', '-r', realpath($args['apk'] ?? ROOT . '/dist/surface-android.apk'));
    if (isset($args['reset-data'])) {
        ensure(str_starts_with($args['serial'], 'emulator-'), 'Reset requires test emulator');
        adb('shell', 'pm', 'clear', PACKAGE);
    }
    return $args;
}

function adb(string ...$args): string
{
    if (
        ($args[0] ?? '') === 'install'
        && getenv('SURFACE_ANDROID_TEST_WORK')
        && getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
        && !in_array('--no-incremental', $args, true)
    ) {
        // Do not leave an incremental APK stream running while the test changes radios.
        array_splice($args, 1, 0, ['--no-incremental', '--no-streaming']);
    }
    return output([...ADB, ...$args]);
}

function deviceShell(string ...$args): string
{
    return trim(adb('shell', ...$args));
}

/** Verify the receipt and PackageManager without saving the full device dump. */
function installedAndroidBuild(string $apk): object
{
    require_once __DIR__ . '/android-libraries.php';
    ensure(
        ADB === ['adb', '-P', '5038', '-s', 'emulator-5560']
        && getenv('SURFACE_ANDROID_EPHEMERAL') === '1'
        && getenv('SURFACE_ANDROID_TEST_WORK')
        && getenv('ADB_SERVER_PORT') === '5038'
        && preg_match('/^dev\.surfacephp\.[a-z0-9.]+$/D', PACKAGE),
        'Use the isolated emulator test runner',
    );
    $item = androidReceipt($apk, PACKAGE);
    ensure(deviceShell('getprop', 'ro.kernel.qemu') === '1', 'Expected test emulator');
    $dump = deviceShell('dumpsys', 'package', PACKAGE);
    return (object) (verifyInstalledVersion($dump, $item) + ['id' => PACKAGE, 'apkSha256' => $item->apkSha256]);
}

function launch(): void
{
    deviceShell('am', 'force-stop', PACKAGE);
    $result = deviceShell('am', 'start', '-W', '-n', ACTIVITY);
    ensure(!str_contains($result, 'Error'), $result);
}

function tap(int|float $x, int|float $y): void
{
    deviceShell('input', 'tap', (string) round($x), (string) round($y));
}

function pressKey(string $name): void
{
    deviceShell('input', 'keyevent', $name);
}

function focus(): string
{
    preg_match('/^.*mCurrentFocus=.*$/m', deviceShell('dumpsys', 'window'), $result);
    return $result[0] ?? '';
}

function capture(string $name): string
{
    $path = ARTIFACTS . "/$name.png";
    file_put_contents($path, adb('exec-out', 'screencap', '-p'));
    return $path;
}

function screen(string $name, string $lang = 'eng'): array
{
    return words(capture($name), 11, $lang);
}

function locate(string $word, ?string $name = null, string $lang = 'eng', array $absent = []): array
{
    return until(
        function () use ($word, $name, $lang, $absent) {
            $rows = screen($name ?? $word, $lang);
            foreach ($rows as &$row) {
                if (in_array(strtolower($row['text']), $absent, true)) {
                    return null;
                }
                if ($lang === 'rus') {
                    $row['text'] = trim($row['text'], '.,:');
                }
            }
            return position($rows, $word);
        },
        "Missing $word",
        25,
        400000,
    );
}

function waitText(string $expected, string $name, string|array|float|null $tap = null): void
{
    until(
        function () use ($name, $expected, $tap) {
            $rows = screen($name);
            if (stripos(textOf($rows), $expected) === false) {
                return false;
            }
            if (is_float($tap)) {
                [$w, $h] = getimagesize(ARTIFACTS . "/$name.png");
                tap($w / 4, $h * $tap);
            } elseif ($tap !== null) {
                [$word, $offset] = is_array($tap) ? $tap : [$tap, 0];
                $point = position(array_reverse($rows), $word);
                if (!$point) {
                    return false;
                }
                tap($point[0], $point[1] + $offset);
            }
            return true;
        },
        "Missing $expected",
        30,
        400000,
    );
}

function cropped(string $name, float $width, float $height, bool $both = false, int $psm = 11): array
{
    $path = capture($name);
    [$w, $h] = getimagesize($path);
    $top = intdiv($h, 24);
    $crop = (int) ($w * $width) . 'x' . (int) ($h * $height) . "+0+$top";
    $target = ARTIFACTS . "/$name-ocr.png";
    $rows = [];
    foreach ($both ? [false, true] : [true] as $threshold) {
        $filters = $threshold ? ['-threshold', '45%', '-negate'] : [];
        run(['magick', $path, '-crop', $crop, '+repage', '-colorspace', 'gray', ...$filters, '-alpha', 'off', $target]);
        array_push($rows, ...words($target, $psm, 'eng', $top));
    }
    return $rows;
}

function nodes(): array
{
    $data = adb('exec-out', 'uiautomator', 'dump', '/dev/tty');
    $end = strpos($data, '</hierarchy>');
    if ($end === false) {
        return [];
    }
    $xml = simplexml_load_string(substr($data, 0, $end + 12));
    return array_map(fn($node) => ((array) $node)['@attributes'], $xml->xpath('//node'));
}

function tapNode(array $node): void
{
    preg_match_all('/-?\d+/', $node['bounds'], $matches);
    [$x, $y, $right, $bottom] = $matches[0];
    ensure($right > $x && $bottom > $y, 'Invalid node bounds');
    tap(($x + $right) / 2, ($y + $bottom) / 2);
}

function findAppButton(array $tree, string $label): ?array
{
    return array_find(
        $tree,
        static fn($node) => $node['package'] === PACKAGE
        && $node['class'] === 'android.widget.Button'
        && $node['enabled'] === 'true'
        && $node['clickable'] === 'true'
        && in_array($label, [$node['text'], $node['content-desc']], true),
    );
}

function appButton(string $label): array
{
    return until(static fn() => findAppButton(nodes(), $label), 'Missing app button: ' . $label, 20);
}

function bands(string $image, int $x, int $min, callable $test): array
{
    $pixels = output(['magick', $image, '-crop', "1x+$x+0", '+repage', '-depth', '8', 'rgb:-']);
    $mask = '';
    for ($i = 0; $i < strlen($pixels); $i += 3) {
        $mask .= $test(ord($pixels[$i]), ord($pixels[$i + 1]), ord($pixels[$i + 2])) ? '1' : '0';
    }
    preg_match_all('/1{' . $min . ',}/', $mask, $matches, PREG_OFFSET_CAPTURE);
    return array_map(fn($m) => [$m[1], strlen($m[0])], $matches[0]);
}
