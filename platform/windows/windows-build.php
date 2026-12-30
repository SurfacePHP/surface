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

function windowsCleanup(string $stage): void
{
    // A scanner may still have just-written files open.
    for ($attempt = 0; ; ++$attempt) {
        try {
            removeTree($stage);
            return;
        } catch (RuntimeException $error) {
            if ($attempt >= 40) {
                throw $error;
            }
            usleep(200000);
            clearstatcache();
        }
    }
}

function windowsBundle(string $project, string $path, string $id, bool $release, string $format): void
{
    $output = windowsDestination($path);
    $prefix = rtrim($project, '\\') . '\\';
    ensure(
        !file_exists($output) && !is_link($output) && !str_starts_with(mb_strtolower($output), mb_strtolower($prefix)),
        "Output must be a new path outside the project: $output",
    );
    $label = getenv('SURFACE_APP_LABEL') ?: basename($project);
    $version = getenv('SURFACE_APP_VERSION') ?: '0.1.0';
    if ($format !== 'bundle') {
        ensure(strtolower(pathinfo($output, PATHINFO_EXTENSION)) === $format, "Output must end in .$format");
        ensure((bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{1,98}[A-Za-z0-9]$/D', $id)
            && !preg_match('/^(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$)/i', $id)
            && ($format !== 'msix' || strlen($id) <= 50),
            'Use a stable SURFACE_APP_ID (3-100 characters, max 50 for MSIX; letters, digits, dots and hyphens)');
        ensure(!preg_match('/[<>:"|?*\\\\\\/\x00-\x1f]|[. ]$/D', $label), 'Invalid SURFACE_APP_LABEL');
    }
    $ps = getenv('SystemRoot') . '\System32\WindowsPowerShell\v1.0\powershell.exe';
    $powershell = [$ps, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File'];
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
        file_put_contents("$stage/app-name", "$label\r\n");
        stageDesktopInfo($stage, $id, $label, $version, $release);
        if ($icon = getenv('SURFACE_WINDOWS_ICON')) {
            ensure(is_file($icon) && !is_link($icon) && file_get_contents($icon, false, null, 0, 4) === "\0\0\1\0",
                'SURFACE_WINDOWS_ICON must be an ICO file');
            copy($icon, "$stage/app.ico");
        }
        file_put_contents("$stage/run.cmd", "@echo off\r\n\"%~dp0app.exe\" %*\r\nexit /b %ERRORLEVEL%\r\n");
        if ($release) {
            ensure(is_file($ps), 'Signing requires Windows PowerShell');
            run([...$powershell, __DIR__ . '/sign.ps1', "$stage/app.exe"]);
        }
        if ($format !== 'bundle') {
            $work = temporary(dirname($output), '.surface-package-');
            try {
                $file = "$work/setup.$format";
                if ($format === 'exe') {
                    $pack = [__DIR__ . '/surface-pack.exe', __DIR__ . '/surface-setup.exe', $stage, $file, $version];
                    if ($publisher = getenv('SURFACE_APP_PUBLISHER')) {
                        $pack[] = $publisher;
                    }
                    run($pack);
                } else {
                    run([...$powershell, __DIR__ . '/package.ps1', $format, $stage, $file, $version], $work);
                }
                ensure(is_file($file) && filesize($file) > 0, "Missing $format output");
                if ($release) {
                    run([...$powershell, __DIR__ . '/sign.ps1', $file]);
                }
                ensure(!file_exists($output) && !is_link($output), 'Output already exists');
                rename($file, $output);
                echo "Installer written to $output\n";
            } finally {
                windowsCleanup($work);
            }
            return;
        }
        rename($stage, $output);
        echo "Native app installed at $output\\app.exe\n";
    } finally {
        if (is_dir($stage)) {
            windowsCleanup($stage);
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
$format = null;
while ($args) {
    $arg = array_shift($args);
    if ($command === 'build' && in_array(strtolower($arg), ['--release', '-release'], true) && !$release) {
        $release = true;
    } elseif ($command === 'build' && ($arg === '--installer' || $arg === '--format' || str_starts_with($arg, '--format='))) {
        ensure($format === null, 'Supply one package format');
        $format = $arg === '--installer' ? 'exe' : ($arg === '--format' ? array_shift($args) : substr($arg, 9));
        ensure(in_array($format, ['bundle', 'exe', 'msi', 'msix'], true), 'Expected bundle, exe, msi or msix');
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
    $format ??= 'bundle';
    $suffix = $format === 'bundle' ? '.surface' : "-setup.$format";
    windowsBundle($project, $paths[1] ?? $project . $suffix, $id, $release, $format);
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
