<?php

declare(strict_types=1);

require __DIR__ . '/plugins.php';

function windowsDestination(string $path): string
{
    $parent = realpath(dirname($path));
    ensure($parent && is_dir($parent), 'Output parent does not exist: ' . dirname($path));
    $name = basename($path);
    ensure(
        $name !== '' && !preg_match('/[<>:"|?*\x00-\x1f]|[. ]$/D', $name)
        && !preg_match('/^(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$)/i', $name),
        "Invalid directory name: $name",
    );
    return rtrim($parent, '\\') . '\\' . $name;
}

function windowsProject(string $path): void
{
    $output = windowsDestination($path);
    ensure(!file_exists($output) && !is_link($output), "Project already exists: $output");
    $stage = temporary(dirname($output), '.surface-new-');
    try {
        foreach (['app.php', 'composer.json'] as $file) {
            copy(__DIR__ . "/templates/$file", "$stage/$file");
        }
        file_put_contents("$stage/.gitignore", "/vendor/\r\n/dist/\r\n/.surface/\r\n");
        rename($stage, $output);
        echo "Created $output\n";
    } finally {
        if (is_dir($stage)) {
            removeTree($stage);
        }
    }
}

function windowsBundle(string $project, string $path, string $id, bool $release): void
{
    $output = windowsDestination($path);
    $prefix = rtrim($project, '\\') . '\\';
    ensure(
        !file_exists($output) && !is_link($output) && !str_starts_with(mb_strtolower($output), mb_strtolower($prefix)),
        "Output must be a new directory outside the project: $output",
    );
    if ($release) {
        ensure(
            preg_match('/^[a-f0-9]{40}$/iD', (string) getenv('SURFACE_WINDOWS_CERT_THUMBPRINT')) === 1,
            'Set SURFACE_WINDOWS_CERT_THUMBPRINT to a code signing certificate thumbprint.',
        );
    }
    $features = nativeFeatures($project);
    $runner = !$features && getenv('SURFACE_FULL_RUNTIME') !== '1' && is_file(__DIR__ . '/surface-core.exe')
        ? 'surface-core.exe' : 'surface-app.exe';
    $stage = temporary(dirname($output), '.surface-build-');
    try {
        copy(__DIR__ . "/$runner", "$stage/app.exe");
        foreach (['php.exe', 'php.ini', 'LICENSE', 'PHP-LICENSE', 'NSH-LICENSE'] as $file) {
            copy(__DIR__ . "/$file", "$stage/$file");
        }
        foreach (new FilesystemIterator(__DIR__) as $file) {
            if (strtolower($file->getExtension()) === 'dll') {
                ensure(!$file->isLink() && $file->isFile(), 'Invalid runtime DLL');
                copy($file->getPathname(), "$stage/" . $file->getFilename());
            }
        }
        foreach (['ext', 'sdk'] as $folder) {
            copyTree(__DIR__ . "/$folder", "$stage/$folder");
        }
        stagePlugins($project, 'windows/x64', "$stage/app-plugins", __DIR__ . '/plugins');
        stageProject($project, "$stage/app");
        file_put_contents("$stage/app-id", "$id\r\n");
        file_put_contents("$stage/app-name", basename($project) . "\r\n");
        file_put_contents("$stage/run.cmd", "@echo off\r\n\"%~dp0app.exe\" %*\r\nexit /b %ERRORLEVEL%\r\n");
        if ($release) {
            $ps = getenv('SystemRoot') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
            ensure(is_file($ps), 'Signing requires Windows PowerShell');
            run([$ps, '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', __DIR__ . '/sign.ps1', "$stage/app.exe"]);
        }
        rename($stage, $output);
        echo "Native app installed at $output\\app.exe\n";
    } finally {
        if (is_dir($stage)) {
            removeTree($stage);
        }
    }
}

$command = strtolower($argv[1] ?? '');
ensure(in_array($command, ['new', 'check', 'run', 'build'], true), 'Unknown command. Run surface --help.');
$args = array_slice($argv, 2);
$paths = [];
$release = false;
$noReload = false;
$platform = false;
while ($args) {
    $arg = array_shift($args);
    if ($command === 'build' && in_array(strtolower($arg), ['--release', '-release'], true) && !$release) {
        $release = true;
    } elseif ($command === 'run' && in_array(strtolower($arg), ['--no-reload', '-noreload'], true) && !$noReload) {
        $noReload = true;
    } elseif ($command === 'build' && !$platform && ($arg === '--platform' || str_starts_with($arg, '--platform='))) {
        ensure(($arg === '--platform' ? array_shift($args) : substr($arg, 11)) === 'windows', 'Expected windows');
        $platform = true;
    } else {
        ensure(!str_starts_with($arg, '-') && count($paths) < ($command === 'build' ? 2 : 1),
            "Unexpected argument: $arg. Run surface --help.");
        $paths[] = $arg;
    }
}
if ($command === 'new') {
    ensure(isset($paths[0]), 'Usage: surface new <directory>');
    windowsProject($paths[0]);
    exit(0);
}
$project = realpath($paths[0] ?? '.');
ensure($project && is_file("$project/app.php") && !is_file("$project/surface.web.json"),
    'Expected a native project containing app.php');
$id = is_file(__DIR__ . '/app-id') ? trim(file_get_contents(__DIR__ . '/app-id'))
    : (getenv('SURFACE_APP_ID') ?: 'dev.surfacephp.' . substr(hash('sha256', $project), 0, 32));
if ($command === 'build') {
    windowsBundle($project, $paths[1] ?? "$project.surface", $id, $release);
    exit(0);
}

$plugins = temporary(sys_get_temp_dir(), 'surface-plugins-');
try {
    stagePlugins($project, 'windows/x64', $plugins, __DIR__ . '/plugins');
    putenv("SURFACE_APP_ID=$id");
    putenv('SURFACE_AUTOLOAD=' . __DIR__ . '/sdk/autoload.php');
    putenv("SURFACE_PLUGIN_DIR=$plugins");
    $cmd = [__DIR__ . '/surface-native.exe'];
    if ($command === 'check') {
        $cmd[] = '--check';
    } elseif (!$noReload) {
        $cmd = [PHP_BINARY, __DIR__ . '/watch-project.php', $project, '--', ...$cmd];
    }
    $process = proc_open([...$cmd, "$project/app.php"], [STDIN, STDOUT, STDERR], $pipes, $project);
    $code = proc_close($process);
} finally {
    removeTree($plugins);
}
exit($code);
