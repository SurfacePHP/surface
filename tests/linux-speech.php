<?php

declare(strict_types=1);

require __DIR__ . '/display.php';
ensure(PHP_OS_FAMILY === 'Linux' && is_file(SDK) && is_executable('/usr/bin/python3'), 'Use an installed Linux SDK');
$ui = new TestDisplay($argv[1]);
$dir = $ui->dir;
$env = array_intersect_key($ui->env, array_flip([
    'PATH',
    'LANG',
    'DISPLAY',
    'SURFACE_TEST_DISPLAY',
    'XAUTHORITY',
    'GDK_BACKEND',
    'XDG_CACHE_HOME',
    'XDG_DATA_HOME',
    'SURFACE_LOCAL_RELEASE',
    'TESSDATA_PREFIX',
])) + ['HOME' => $dir, 'TMPDIR' => $dir, 'SURFACE_DATA_DIR' => $dir, 'COMPOSER_DISABLE_NETWORK' => '1'];
output([SDK, 'new', "$dir/Example"], $dir, $env);
output([SDK, 'plugin', 'add', 'speech'], "$dir/Example", $env);
copy(__DIR__ . '/runtime/speech/app.php', "$dir/Example/app.php");
output([SDK, 'build', "$dir/Example", "$dir/Bundle"], $dir, $env);
removeTree("$dir/Example");
mkdir("$dir/bin", 0700);
touch("$dir/model");
touch("$dir/probe");
foreach (['bash', 'dirname'] as $name) {
    symlink("/usr/bin/$name", "$dir/bin/$name");
}
foreach (['ffmpeg', 'whisper-cli'] as $tool) {
    copy(__DIR__ . '/speech-helper.py', "$dir/bin/$tool");
    chmod("$dir/bin/$tool", 0700);
}
$env['PATH'] = "$dir/bin";
writeJson("$ui->artifacts/inputs.json", [
    'test' => hash_file('sha256', __FILE__),
    'helper' => hash_file('sha256', __DIR__ . '/speech-helper.py'),
    'app' => hash_file('sha256', "$dir/Bundle/app/app.php"),
    'host' => hash_file('sha256', "$dir/Bundle/surface.bin"),
]);
$failures = [];
foreach ([
    'model' => 'Unavailable',
    'permissions' => 'Unavailable',
    'sequence' => 'Retry verified',
    'close' => 'Recording fixture',
    'kill' => 'Recording fixture',
] as $case => $expected) {
    foreach (['result', 'checks', 'pid', 'calls'] as $key) {
        if (is_file("$dir/$key")) {
            unlink("$dir/$key");
        }
    }
    chmod("$dir/bin/whisper-cli", $case === 'permissions' ? 0600 : 0700);
    $ui->env = $env
    + ['SURFACE_WHISPER_MODEL' => "$dir/" . ($case === 'model' ? 'absent' : 'model'), 'SURFACE_SPEECH_TEST' => $case];
    $ui->start(["$dir/Bundle/surface"], 'Speech fixture', $case);
    until(static fn() => is_file("$dir/result"), "Speech status: $case", 12);
    $value = file_get_contents("$dir/result");
    $ui->shot($case);
    if (in_array($case, ['close', 'kill'], true) && $value === $expected) {
        until(static fn() => is_file("$dir/pid") && (int) file_get_contents("$dir/pid") > 1, 'Helper PID');
    }
    $case === 'kill' ? $ui->stop() : $ui->close();
    $checks = is_file("$dir/checks") ? file("$dir/checks", FILE_IGNORE_NEW_LINES) : [];
    $calls = is_file("$dir/calls") ? file("$dir/calls", FILE_IGNORE_NEW_LINES) : [];
    $pid = is_file("$dir/pid") ? (int) file_get_contents("$dir/pid") : null;
    $stopped = static function () use ($pid) {
        return !$pid || !is_file("/proc/$pid/cmdline") || file_get_contents("/proc/$pid/cmdline") === '';
    };
    try {
        until($stopped, 'Stop helper', 1.0, 50000);
    } catch (RuntimeException) {
        // Only signal the helper we started, after checking its full script path.
        if (
            $pid > 1
            && is_file("/proc/$pid/cmdline")
            && str_contains(file_get_contents("/proc/$pid/cmdline"), "\0$dir/bin/ffmpeg\0")
        ) {
            posix_kill($pid, SIGKILL);
        }
        $failures[] = "$case: orphan helper";
    }
    $left = glob("$dir/surface-speech-*");
    if ($case !== 'kill' && $left !== []) {
        $failures[] = "$case: leftover temporary files";
    }
    foreach ($left as $folder) {
        removeTree($folder);
    }
    if (
        $value !== $expected
        || $case === 'sequence'
        && (!in_array('Aborted pending request', $checks, true) || $calls !== ['failure', 'retry'])
        || $expected === 'Unavailable' && $pid
    ) {
        $failures[] = "$case: $value";
    }
    writeJson("$ui->artifacts/$case.json", compact('case', 'expected', 'value', 'checks', 'calls', 'failures'));
    echo "$case: $value, " . count($checks) . " assertions\n";
}
ensure(!$failures, implode(', ', $failures));
echo "Speech tools, session, error, retry, abort, shutdown and parent death passed\n";
