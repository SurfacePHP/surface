<?php

declare(strict_types=1);

require_once __DIR__ . '/cli.php';

const POLL_US = 350_000;
const SETTLE_US = 90_000;
// Share this list with the Linux helper. Log and temporary file writes
// should not wake the scanner for every request in a busy project.
const WATCH_IGNORED_SUFFIXES = ['.log', '.sqlite', '.sqlite3', '.tmp', '~'];

function webConfig(string $project): ?object
{
    try {
        return readJson("$project/surface.web.json");
    } catch (Throwable) {
        return null; // Editors can briefly leave a partial file during a save.
    }
}

function snapshotFiles(string $project, ?array &$directories = null): array
{
    clearstatcache();
    $source = webConfig($project)->source ?? '.';
    $roots = [$project];
    if (is_string($source) && $source !== '.') {
        $path = realpath(str_starts_with($source, '/') ? $source : "$project/$source");
        if ($path && is_dir($path) && $path !== $project) {
            $roots[] = $path;
        }
    }
    $files = [];
    foreach ($roots as $root) {
        if ($directories !== null) {
            $directories[$root] = @fileinode($root);
        }
        $tree = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $item) use ($root, &$directories): bool {
                if ($item->isLink()) {
                    return false;
                }
                $name = $item->getFilename();
                if (!$item->isDir()) {
                    foreach (WATCH_IGNORED_SUFFIXES as $suffix) {
                        if (str_ends_with($name, $suffix)) {
                            return false;
                        }
                    }
                    return true;
                }
                $included = (
                    !in_array(
                        $name,
                        ['.git', '.surface', 'vendor', 'node_modules', 'target', 'dist', 'storage', '__pycache__'],
                        true,
                    )
                    && !(
                        $item->getPath() === $root . DIRECTORY_SEPARATOR . 'var'
                        && in_array($name, ['cache', 'log', 'sessions'], true)
                    )
                    && !($item->getPath() === $root . DIRECTORY_SEPARATOR . 'bootstrap' && $name === 'cache')
                );
                if ($included && $directories !== null) {
                    $directories[$item->getPathname()] = @fileinode($item->getPathname());
                }
                return $included;
            },
        );
        foreach (new RecursiveIteratorIterator(
            $tree,
            flags: RecursiveIteratorIterator::CATCH_GET_CHILD,
        ) as $path => $item) {
            $stat = @stat($path);
            if (!$stat || !$item->isFile()) {
                continue;
            }
            // PHP timestamps have one-second precision. Catch same-size edits too.
            $files[$path] = [
                $stat['mtime'],
                $stat['size'],
                $stat['ino'],
                $stat['size'] <= 1048576 ? @hash_file('xxh3', $path) : null,
            ];
        }
    }
    return $files;
}

/** Inotify wakes the existing scanner. Its snapshot remains authoritative. */
final class ProjectWatch
{
    private $process = null;
    private array $pipes = [];
    private array $directories = [];
    private int $scanned = 0;
    private int $retry = 0;

    public function __construct(private readonly string $project) {}

    public function close(): void
    {
        if ($this->process) {
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            $this->pipes = [];
            if (proc_get_status($this->process)['running']) {
                // This process only owns kernel watches, with no data to flush.
                // A child application may still hold a copy of its stdin.
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
            $this->process = null;
        }
        $this->directories = [];
    }

    public function __destruct()
    {
        $this->close();
    }

    private function arm(array $directories): bool
    {
        $binary = __DIR__ . '/surface-watch';
        if (PHP_OS_FAMILY !== 'Linux' || !is_executable($binary) || !function_exists('proc_open')
            || !function_exists('stream_select') || getenv('SURFACE_WATCH_POLL') === '1') {
            return false;
        }
        $this->process = @proc_open(
            [$binary, ...WATCH_IGNORED_SUFFIXES],
            [['pipe', 'r'], ['pipe', 'w'], STDERR],
            $this->pipes,
        );
        if (!$this->process) {
            return false;
        }
        if (!stream_set_blocking($this->pipes[0], false) || !stream_set_blocking($this->pipes[1], false)) {
            return false;
        }
        $deadline = hrtime(true) + 2_000_000_000;
        $data = implode("\0", array_keys($directories)) . "\0\0";
        for ($at = 0; $at < strlen($data); $at += $written) {
            $read = $except = null;
            $write = [$this->pipes[0]];
            $left = intdiv($deadline - hrtime(true), 1000);
            if ($left <= 0 || @stream_select($read, $write, $except, intdiv($left, 1000000), $left % 1000000) !== 1) {
                return false;
            }
            $written = @fwrite($this->pipes[0], substr($data, $at, 16384));
            if (!$written) {
                return false;
            }
        }
        $read = [$this->pipes[1]];
        $write = $except = null;
        $left = intdiv($deadline - hrtime(true), 1000);
        if ($left <= 0 || @stream_select($read, $write, $except, intdiv($left, 1000000), $left % 1000000) !== 1
            || @fread($this->pipes[1], 1) !== '+') {
            return false;
        }
        $this->directories = $directories;
        return true;
    }

    public function snapshot(): array
    {
        $directories = [];
        $files = snapshotFiles($this->project, $directories);
        $this->scanned = hrtime(true);
        if ($this->scanned >= $this->retry && $directories != $this->directories) {
            $this->close();
            if ($this->arm($directories)) {
                // An edit can land between the first stat and inotify_add_watch.
                $armed = [];
                $files = snapshotFiles($this->project, $armed);
                if ($armed != $directories) {
                    $this->close();
                }
            } else {
                $this->close();
                $this->retry = $this->scanned + 10_000_000_000;
            }
        }
        return $files;
    }

    /** Wait at most one polling interval, so child exits are still noticed. */
    public function due(bool $wait): bool
    {
        if (!$this->process) {
            if ($wait) {
                usleep(POLL_US);
            }
            return $wait || hrtime(true) - $this->scanned >= POLL_US * 1000;
        }
        $read = [$this->pipes[1]];
        $write = $except = null;
        $ready = @stream_select($read, $write, $except, 0, $wait ? POLL_US : 0);
        if ($ready === false || ($ready && !@fread($this->pipes[1], 65536))) {
            $this->close();
            return true;
        }
        // A safety scan catches filesystems without reliable notifications.
        return $ready > 0 || hrtime(true) - $this->scanned >= 5_000_000_000;
    }
}

function onInterrupt(callable $callback): void
{
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, $callback);
        pcntl_signal(SIGTERM, $callback);
    } elseif (function_exists('sapi_windows_set_ctrl_handler')) {
        sapi_windows_set_ctrl_handler($callback);
    }
}

function launchProcess(array $command, array $descriptors, &$pipes, ?string $cwd = null)
{
    if (function_exists('posix_setsid') && function_exists('pcntl_exec')) {
        // Start the session in the child, before exec, to include launcher descendants.
        array_unshift(
            $command,
            PHP_BINARY,
            '-r',
            'if (posix_setsid() < 0) exit(1); pcntl_exec($argv[1], array_slice($argv, 2)); exit(1);',
            '--',
        );
    } elseif (PHP_OS_FAMILY === 'Linux') {
        array_unshift($command, 'setsid');
    }
    $process = proc_open($command, $descriptors, $pipes, $cwd, options: ['create_process_group' => true]);
    return $process;
}

function stopProcess(&$process): void
{
    if (!$process) {
        return;
    }
    $status = proc_get_status($process);
    if ($status['running']) {
        $pid = $status['pid'];
        if ($pid <= 0) {
            proc_terminate($process);
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $taskkill = getenv('SystemRoot') . '\\System32\\taskkill.exe';
            $kill = proc_open([$taskkill, '/PID', (string) $pid, '/T', '/F'], [
                STDIN, ['file', 'NUL', 'w'], ['file', 'NUL', 'w'],
            ], $pipes);
            if (!$kill || proc_close($kill) !== 0) {
                proc_terminate($process);
            }
        } else {
            $signal = static function (int $sig) use ($pid, $process): void {
                if (function_exists('posix_kill')) {
                    if (!posix_kill(-$pid, $sig)) {
                        proc_terminate($process, $sig);
                    }
                } else {
                    $kill = proc_open(['/bin/kill', "-$sig", '--', "-$pid"], [
                        STDIN, STDOUT, ['file', '/dev/null', 'w'],
                    ], $pipes);
                    if (!$kill || proc_close($kill) !== 0) {
                        proc_terminate($process, $sig);
                    }
                }
            };
            $signal(15);
            for ($i = 0; $i < 80 && proc_get_status($process)['running']; ++$i) {
                usleep(50_000);
            }
            if (proc_get_status($process)['running']) {
                $signal(9);
            }
        }
    }
    proc_close($process);
    $process = null;
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
$deploy = $argv[1] === '--deploy';
$index = $deploy ? 2 : 1;
$project = realpath($argv[$index]);
$command = array_slice($argv, $index + 2);
ensure($project && $command && $argv[$index + 1] === '--', 'Expected a project directory and launch command');
ensure(
    is_file("$project/app.php") || is_file("$project/surface.web.json"),
    'Project must contain app.php or surface.web.json',
);
$state = null;
putenv('SURFACE_RELOAD_STATE_FILE');
if (!$deploy && (!is_file("$project/surface.web.json") || (webConfig($project)->mode ?? '') === 'hybrid')) {
    $state = temporary(sys_get_temp_dir(), 'surface-reload-');
    putenv("SURFACE_RELOAD_STATE_FILE=$state/signals.json");
}
$process = null;
$watch = new ProjectWatch($project);
$running = true;
onInterrupt(static function () use (&$running): void {
    $running = false;
});
try {
    $previous = $watch->snapshot();
    echo "SurfacePHP live reload enabled. Ctrl+C to stop.\n";
    $launch = static fn() => launchProcess($command, [STDIN, STDOUT, STDERR], $pipes);
    $process = $launch();
    while ($running) {
        $current = $watch->due(true) && $running ? $watch->snapshot() : $previous;
        if ($previous != $current) {
            do {
                $previous = $current;
                usleep(SETTLE_US);
                $current = $watch->snapshot();
            } while ($running && $previous != $current);
            if (!$running) {
                break;
            }
            echo "Source changed; reloading application...\n";
            stopProcess($process);
            $process = $launch();
        } elseif ($process && !($status = proc_get_status($process))['running']) {
            stopProcess($process);
            if ($status['exitcode'] !== 0) {
                echo "Application exited with an error; waiting for source changes.\n";
            } elseif (!$deploy) {
                break;
            }
        }
    }
} finally {
    $watch->close();
    stopProcess($process);
    if ($state) {
        removeTree($state);
    }
}
exit($running ? 0 : 130);
