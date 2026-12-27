<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/build.php';

function testCommandLine(int $pid): string|false
{
    $file = "/proc/$pid/cmdline";
    try {
        return file_get_contents($file);
    } catch (RuntimeException $error) {
        clearstatcache(true, $file);
        if (is_file($file)) {
            throw $error;
        }
        return false;
    }
}

/** Keep stdout and diagnostics separate, including on Windows where pipes can block. */
function testProcess(array $cmd, int $seconds, ?string $cwd = null, ?array $env = null, bool $check = true): array
{
    $out = tmpfile();
    $err = tmpfile();
    $proc = proc_open($cmd, [['pipe', 'r'], $out, $err], $pipes, $cwd, $env, ['bypass_shell' => true]);
    ensure(is_resource($proc), "Cannot start $cmd[0]");
    fclose($pipes[0]);
    $deadline = hrtime(true) + ($seconds * 1_000_000_000);
    try {
        while (($status = proc_get_status($proc))['running']) {
            if (hrtime(true) >= $deadline) {
                proc_terminate($proc, 9);
                throw new RuntimeException("Timed out after {$seconds}s: $cmd[0]");
            }
            usleep(20000);
        }
        $code = $status['exitcode'];
        rewind($out);
        rewind($err);
        $stdout = stream_get_contents($out);
        $stderr = stream_get_contents($err);
        if ($check && $code !== 0) {
            throw new RuntimeException("$cmd[0] exited $code: " . substr($stderr, 0, 2000));
        }
        return [$code, $stdout, $stderr];
    } finally {
        proc_close($proc);
        fclose($out);
        fclose($err);
    }
}

function testReportJson(array $data): string
{
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

function testReport(string $path, array $data): void
{
    directory(dirname($path));
    $json = testReportJson($data);
    $file = fopen($path, 'xb');
    ensure(fwrite($file, $json) === strlen($json), "Incomplete report: $path");
    fclose($file);
}
