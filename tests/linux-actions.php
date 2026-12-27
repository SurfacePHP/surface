<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once __DIR__ . '/private-display.php';

const ACTION_PACKAGES = [
    'background-tasks',
    'ble',
    'calendar',
    'camera',
    'clipboard',
    'contacts',
    'device',
    'force-update',
    'location',
    'native-maps',
    'network',
    'notifications',
    'qr-scanner',
    'share',
    'shortcuts',
    'text-to-speech',
];

const ACTION_URL = 'https://updates.example.invalid/download?build=43';

const ACTION_ID = 'dev.surfacephp.actions';

function actionShortcut(string $home, string $bundle, array $env, string $out): string
{
    $desktop = "$home/data/applications/surface-" . ACTION_ID . '-read.desktop';
    $text = file_get_contents($desktop);
    ensure(
        str_contains($text, "Name=Read Ω\n")
        && str_contains($text, "Exec=\"$bundle/surface\" --surface-shortcut=read\n"),
        'Shortcut name or launcher mismatch',
    );
    testProcess(['desktop-file-validate', $desktop], 10);
    $target = __DIR__ . '/x11/target';
    testProcess([
        'cargo',
        'build',
        '--offline',
        '--locked',
        '-j1',
        '--manifest-path',
        __DIR__ . '/x11/Cargo.toml',
        '--target-dir',
        $target,
    ], 120);
    $child = ['SURFACE_OPERATION_PROBE' => 'take', 'SURFACE_LAUNCH_SHORTCUT' => 'ignored'] + $env;
    $x = static fn(...$args) => testProcess(["$target/debug/surface-x11-probe", ...$args], 5, $home, $child)[1];
    $log = fopen("$out/launcher.log", 'xb');
    $proc = proc_open(['/usr/bin/gio', 'launch', $desktop], [STDIN, $log, $log], $pipes, $home, $child);
    try {
        until(fn() => !proc_get_status($proc)['running'], 'GIO launcher', 10);
        ensure(proc_get_status($proc)['exitcode'] === 0, 'GIO failed');
    } finally {
        stopTest($proc);
        fclose($log);
    }
    $win = until(fn() => trim($x('find', 'SurfacePHP')), 'Shortcut window', 8);
    try {
        $x('focus', $win);
        until(
            static function () use ($x, $win, $home, $out) {
                file_put_contents("$home/shot.ppm", $x('shot', $win));
                testProcess(['magick', "$home/shot.ppm", '-resize', '200%', "$out/shortcut.png"], 6);
                $text = testProcess(['tesseract', "$out/shortcut.png", 'stdout', '--psm', '6'], 6)[1];
                return str_contains(strtolower($text), 'take verified');
            },
            'Delivered shortcut',
            8,
        );
    } finally {
        $x('close', $win);
    }
    until(fn() => trim($x('find', 'SurfacePHP')) === '', 'Shortcut close', 8);
    return $desktop;
}

function actionEngine(string $home, int $pid): bool
{
    return $pid > 1 && in_array("$home/bin/espeak-ng", explode("\0", (string) testCommandLine($pid)), true);
}

function actionEngines(string $home): array
{
    $texts = [];
    $orphan = false;
    foreach (file("$home/tts-pids", FILE_IGNORE_NEW_LINES) as $line) {
        [$id, $text] = explode(' ', $line, 2);
        $pid = (int) $id;
        try {
            until(fn() => !actionEngine($home, $pid), 'Speech engine exit', 1, 50000);
        } catch (RuntimeException $error) {
            if (actionEngine($home, $pid)) {
                posix_kill($pid, SIGKILL);
                $orphan = true;
            }
        }
        $texts[] = $text;
    }
    ensure(!$orphan, 'Speech helper still active after application exit');
    return $texts;
}

function actionCrash(string $home, string $bundle, array $env): void
{
    $proc = proc_open(
        ["$bundle/surface", '--check'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], STDERR],
        $pipes,
        $home,
        ['SURFACE_OPERATION_PROBE' => 'speech-crash'] + $env,
    );
    try {
        $pid = proc_get_status($proc)['pid'];
        until(
            fn() => is_file("$home/speaking") && file_get_contents("$home/speaking") === (string) $pid,
            'Speech start',
            5,
        );
        $lines = file("$home/tts-pids");
        ensure(
            proc_get_status($proc)['running'] && actionEngine($home, (int) end($lines)),
            'Expected active test helper',
        );
        proc_terminate($proc, SIGKILL);
        $status = until(
            static function () use ($proc) {
                $state = proc_get_status($proc);
                return $state['running'] ? null : $state;
            },
            'Interrupted host',
            5,
        );
        ensure(
            $status['termsig'] === SIGKILL && actionEngines($home) === ['Fixture Ω', 'Fixture Ω'],
            'Interrupted engine lifecycle',
        );
    } finally {
        stopTest($proc);
    }
}

function actionCamera(): bool
{
    return array_any(range(0, 31), fn($i) => file_exists("/dev/video$i") && filetype("/dev/video$i") === 'char');
}

function actionVerify(string $name, array $calls, string $home): void
{
    $sent = array_column(array_filter($calls, fn($call) => $call[1] === 'ok'), 2);
    $expected = match ($name) {
        'native-maps' => [
            ['https://www.openstreetmap.org/?mlat=51.5&mlon=-0.125#map=17/51.5/-0.125'],
            ['https://www.openstreetmap.org/?mlat=51.5&mlon=-0.125#map=14/51.5/-0.125'],
            ['https://www.google.com/maps/dir/?api=1&destination=51.5,-0.125'],
            ['https://www.openstreetmap.org/search?query=A%26B+%2B+%CE%A9'],
        ],
        'force-update' => [[ACTION_URL]],
        'notifications' => [['--', '--Urgent', '&lt;b&gt;Test &amp; Ω&lt;/b&gt;']],
        'share' => [['--body', "Demo\n& Ω"], ['--attach', "$home/File Ω.txt", '--attach', "$home/Other.txt"]],
        default => null,
    };
    ensure($expected === null || $sent === $expected, "Unexpected $name arguments");
    if ($name === 'calendar') {
        $body = file_get_contents("$home/import.ics");
        foreach ([
            'BEGIN:VEVENT',
            'DTSTART:19700101T000001Z',
            'DTEND:19700101T010001Z',
            'SUMMARY:A\nATTACH:bad',
            'LOCATION:123\, Demo',
            'DESCRIPTION:Test\; Ω',
            'END:VEVENT',
        ] as $line) {
            ensure(str_contains($body, "$line\r\n"), 'Invalid calendar export');
        }
        ensure(end($sent) === ['https://calendar.google.com/calendar/u/0/r/day/1970/01/01'], 'Invalid calendar URL');
    } elseif ($name === 'contacts') {
        $body = file_get_contents("$home/import.vcf");
        ensure(
            str_contains($body, "FN:A\\, B\\; Ω\\nTEL:123\r\n")
            && str_contains($body, "\r\nTEL:+15550100\r\nEMAIL:demo@example.invalid\r\n"),
            'Incorrect vCard export',
        );
    } elseif ($name === 'text-to-speech') {
        ensure(
            count($sent) === 4 && actionEngines($home) === [...array_fill(0, 4, 'Fixture Ω'), 'Replacement'],
            'Wrong speech invocations',
        );
    } elseif ($name === 'camera') {
        ensure(
            !array_any($calls, fn($call) => $call[0] === 'zenity' && $call[1] === 'missing'),
            'Prompt without camera tool',
        );
        $photos = glob("$home/data/" . ACTION_ID . '/*.jpg');
        if (actionCamera()) {
            $hash = fn($file) => hash_file('sha256', $file);
            ensure(
                count($photos) === 2
                && !array_diff([$hash("$home/small.jpg"), $hash("$home/full.jpg")], array_map($hash, $photos)),
                'Wrong JPEG content or failed capture left files',
            );
            foreach ($photos as $photo) {
                testProcess(['magick', $photo, 'null:'], 10);
            }
        } else {
            ensure(
                !$photos && array_all($calls, fn($call) => $call[0] === 'ffmpeg' && $call[2] === ['-version']),
                'Camera expected unavailable',
            );
        }
    }
}

function actionBuild(string $sdk, string $home, string $bundle, array $packages, array $env): void
{
    $app = "$home/Demo Ω";
    testProcess([$sdk, 'new', $app], 120, $home, $env);
    testProcess([$sdk, 'plugin', 'add', ...$packages], 120, $app, $env);
    copy(__DIR__ . '/runtime/linux-actions/app.php', "$app/app.php");
    copy(__DIR__ . '/runtime/operations.php', "$app/operations.php");
    $updates = in_array('force-update', $packages, true);
    if ($updates) {
        testProcess([$sdk, 'build', $app, "$home/Unconfigured"], 120, $app, $env);
        foreach ([
            'SURFACE_APP_BUILD' => ['0', '9223372036854775808', '-1', '1.1'],
            'SURFACE_UPDATE_URL' => [
                'file:///tmp/invalid',
                'https://user@example.invalid',
                'http://example.invalid/',
                "https://example.invalid/\n",
            ],
        ] as $key => $values) {
            foreach ($values as $value) {
                [$code, $out, $err] = testProcess(
                    [$sdk, 'build', $app, "$home/Rejected"],
                    45,
                    $app,
                    [$key => $value] + $env,
                    false,
                );
                ensure(
                    $code > 0 && str_contains($out . $err, $key) && !file_exists("$home/Rejected"),
                    "Invalid $key or partial build",
                );
            }
        }
    }
    testProcess([$sdk, 'build', $app, $bundle], 120, $app, [
        'SURFACE_APP_BUILD' => '42',
        'SURFACE_UPDATE_URL' => ACTION_URL,
    ] + $env);
    $config = "$bundle/lib/plugins/force-update.json";
    if ($updates) {
        ensure(
            (array) readJson($config) === ['build' => '42', 'url' => ACTION_URL]
            && !file_exists("$home/Unconfigured/lib/plugins/force-update.json"),
            'Wrong update settings',
        );
    } else {
        ensure(!file_exists($config), 'Unexpected app update settings');
    }
    if (in_array('qr-scanner', $packages, true)) {
        copy("$app/vendor/surfacephp/qr-scanner/native/desktop/code.png", "$home/qr.png");
    }
    if (in_array('camera', $packages, true)) {
        $fixture = is_file("$home/qr.png") ? "$home/qr.png" : ROOT . '/plugins/qr-scanner/native/desktop/code.png';
        foreach (['small' => '640', 'full' => '800'] as $file => $width) {
            testProcess(['magick', $fixture, '-resize', $width, "$home/$file.jpg"], 10);
        }
    }
    removeTree($app);
}

umask(0077);
$command = $argv;
[$sdk, $out] = array_splice($argv, 1, 2);
$sdk = realpath($sdk);
$packages = [];
for ($i = 1; $i < count($argv);) {
    if ($argv[$i] === '--package') {
        $packages[] = array_splice($argv, $i, 2)[1];
    } else {
        ++$i;
    }
}
$packages = $packages ?: ACTION_PACKAGES;
$args = options(['cache']);
ensure(
    $sdk
    && is_executable($sdk)
    && !isset($args[0])
    && !array_diff($packages, ACTION_PACKAGES)
    && $packages === array_unique($packages),
    'Expected installed SDK, report directory and known packages',
);
mkdir($out, 0700, true);
$out = realpath($out);
$home = workspace('actions');
$bundle = "$home/Standalone Ω";
$env =
    [
        'PATH' => getenv('PATH'),
        'HOME' => $home,
        'LANG' => 'C.UTF-8',
        'TZ' => 'UTC',
        'TMPDIR' => $home,
        'XDG_DATA_HOME' => "$home/data",
        'XDG_CACHE_HOME' => "$home/cache",
        'XDG_CONFIG_HOME' => "$home/config",
        'DBUS_SESSION_BUS_ADDRESS' => "unix:path=$home/no-session",
        'DBUS_SYSTEM_BUS_ADDRESS' => "unix:path=$home/no-system",
        'COMPOSER_DISABLE_NETWORK' => '1',
        'SURFACE_APP_ID' => ACTION_ID,
        'SURFACE_ACTIONS' => implode(',', $packages),
    ] + array_intersect_key(getenv(), ['SURFACE_LOCAL_RELEASE' => true]);
if (isset($args['cache'])) {
    ensure(is_dir($args['cache']), 'Missing plugin cache');
    $env['SURFACE_PLUGIN_CACHE'] = realpath($args['cache']);
}
actionBuild($sdk, $home, $bundle, $packages, $env);
touch("$home/fixture");
mkdir("$home/bin", 0700);
foreach (['xdg-open', 'xdg-email', 'zenity', 'notify-send', 'nmcli', 'espeak-ng', 'ffmpeg'] as $name) {
    copy(__DIR__ . '/linux-action-helper.php', "$home/bin/$name");
    chmod("$home/bin/$name", 0700);
}
foreach (['bash', 'dirname', 'xclip'] as $name) {
    [$code, $path] = testProcess(['sh', '-c', 'command -v "$1"', 'tool', $name], 5, check: false);
    if ($code === 0) {
        symlink(trim($path), "$home/bin/$name");
    }
}
file_put_contents(
    "$home/sample.vcf",
    "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:A\\, B\\; \r\n Ω\r\nitem1.TEL;TYPE=work:tel:+15550100\r\nEND:VCARD\r\n",
);
foreach (['File Ω.txt', 'Other.txt', 'malformed'] as $file) {
    file_put_contents("$home/$file", "fixture\n");
}
$large = fopen("$home/large.bin", 'xb');
ensure(ftruncate($large, 25 * 1024 * 1024), 'Cannot create oversized fixture');
fclose($large);
if (array_intersect($packages, ['clipboard', 'shortcuts'])) {
    privateDisplay($home, $env, $out);
}
$env = ['PATH' => "$home/bin", 'GSETTINGS_BACKEND' => 'memory', 'GTK_A11Y' => 'none', 'GIO_USE_VFS' => 'local'] + $env;
$report = compact('command')
+ [
    'host' => php_uname(),
    'runnerSha256' => hash_file('sha256', __FILE__),
    'helperSha256' => hash_file('sha256', __DIR__ . '/linux-action-helper.php'),
    'caseSha256' => hash_file('sha256', "$bundle/app/app.php"),
    'operationsSha256' => hash_file('sha256', "$bundle/app/operations.php"),
    'runtimeSha256' => hash_file('sha256', "$bundle/surface.bin"),
];
foreach (glob("$bundle/lib/plugins/*.so") as $lib) {
    $report['libraries'][basename($lib)] = hash_file('sha256', $lib);
}
foreach ($packages as $name) {
    $item = ['status' => 'NOT_RUN', 'checks' => []];
    file_put_contents("$home/calls", '');
    file_put_contents("$home/mode", 'ok');
    $check = static function ($action, $target = null, $graphical = true) use (
        $env,
        $out,
        $home,
        $bundle,
        $name,
        &$item,
    ) {
        $settings = ['SURFACE_OPERATION_PROBE' => $action] + $env;
        if ($name === 'force-update') {
            $settings += ['SURFACE_APP_BUILD' => '999', 'SURFACE_UPDATE_URL' => 'https://other.example.invalid/'];
        }
        if (!$graphical) {
            unset($settings['DISPLAY']);
        }
        [$exit, $stdout, $stderr] = testProcess(
            [($target ?? $bundle) . '/surface', '--check'],
            48,
            $home,
            $settings,
            false,
        );
        file_put_contents("$out/$action.log", $stdout . $stderr);
        ensure(
            $exit === 0 && (json_decode($stdout)->root->props->text ?? null) === "$action verified",
            "$action failed: $exit",
        );
        $item['checks'][] = "$action verified";
    };
    try {
        if ($name === 'clipboard') {
            $check('clipboard-unavailable', graphical: false);
            if (!is_executable("$home/bin/xclip")) {
                $item['status'] = 'BLOCKED';
                throw new RuntimeException('Missing xclip for private display');
            }
        } elseif ($name === 'force-update') {
            $check('no-update', "$home/Unconfigured");
        } elseif ($name === 'text-to-speech') {
            $check('speech-exit');
            ensure(actionEngines($home) === ['Fixture Ω'], 'Missing speech engine');
            actionCrash($home, $bundle, $env);
            $item['checks'][] = 'Engine terminated on SIGKILL';
        } elseif ($name === 'camera') {
            $check('camera-unavailable');
        }
        if ($name !== 'camera' || actionCamera()) {
            $check($name);
        }
        if ($name === 'background-tasks') {
            $check('drain');
        } elseif ($name === 'shortcuts') {
            $link = actionShortcut($home, $bundle, $env, $out);
            $item['checks'][] = 'GIO launch, delivered once';
            $check('remove');
            clearstatcache();
            ensure(!file_exists($link), 'Shortcut retained on disk');
        } elseif ($name === 'clipboard') {
            ensure(
                testProcess(['xclip', '-selection', 'clipboard', '-out'], 3, $home, $env)[1] === 'Overwrite',
                'Clipboard mismatch',
            );
        }
        $calls = array_map(
            fn($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file("$home/calls", FILE_IGNORE_NEW_LINES),
        );
        $item['helperCount'] = count($calls);
        file_put_contents("$out/$name-providers.json", str_replace($home, '$HOME', testReportJson($calls)));
        ensure(!is_file("$home/invalid-call"), 'Invalid helper arguments');
        actionVerify($name, $calls, $home);
        $item['status'] = 'PASS';
    } catch (Throwable $error) {
        $item['status'] = $item['status'] === 'BLOCKED' ? 'BLOCKED' : 'FAIL';
        $item['reason'] = $error->getMessage();
    }
    $report['tests'][$name] = $item;
    echo "$name ", json_encode($item, JSON_THROW_ON_ERROR), "\n";
    writeJson("$out/results.json", $report);
}
exit((int) !array_all($report['tests'], fn($item) => $item['status'] === 'PASS'));
