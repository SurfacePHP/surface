<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/build.php';

function interruptAcceptance(): void
{
    ensure(function_exists('pcntl_async_signals') && function_exists('posix_kill'), 'PHP pcntl and posix required');
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $signal) {
        pcntl_signal($signal, static function ($signal): never {
            pcntl_signal($signal, SIG_IGN);
            throw new AcceptanceInterrupted('Test interrupted');
        });
    }
}

final class AcceptanceInterrupted extends RuntimeException {}

final class AcceptanceBlocked extends RuntimeException {}

final class AcceptanceNA extends RuntimeException {}

function captureAcceptance(array &$command, string $out, array $env, int $timeout): string
{
    $command['timeoutSeconds'] = $timeout;
    $log = $command['log'] ?? null;
    if ($log !== null) {
        directory(dirname("$out/$log"));
    }
    $stream = $log === null ? tmpfile() : fopen("$out/$log", 'x+b');
    // A nested proc_open can seek its inherited stdout back to offset zero.
    // Keep the exclusive reader and give the entire process group an append-only writer.
    $path = stream_get_meta_data($stream)['uri'];
    $writer = fopen($path, 'ab');
    $readerInfo = fstat($stream);
    $writerInfo = fstat($writer);
    ensure(
        $readerInfo['dev'] === $writerInfo['dev'] && $readerInfo['ino'] === $writerInfo['ino'],
        'Command log changed',
    );
    $proc = proc_open(
        ['setsid', '--', ...$command['argv']],
        [['file', '/dev/null', 'r'], $writer, $writer],
        $pipes,
        $command['cwd'],
        $env,
    );
    fclose($writer);
    ensure(is_resource($proc), 'Cannot launch child');
    $status = proc_get_status($proc);
    $pid = $status['pid'];
    try {
        $deadline = hrtime(true) + ($timeout * 1_000_000_000);
        while ($status['running']) {
            ensure(hrtime(true) < $deadline, "Timeout after {$timeout}s");
            usleep(25000);
            $status = proc_get_status($proc);
        }
    } catch (Throwable $error) {
        $command['interrupted'] = true;
        if (!posix_kill(-$pid, SIGTERM)) {
            proc_terminate($proc);
        }
        $grace = hrtime(true) + 5_000_000_000;
        while (($status = proc_get_status($proc))['running'] && hrtime(true) < $grace) {
            usleep(20000);
        }
        posix_kill(-$pid, SIGKILL);
        if ($status['running']) {
            proc_terminate($proc, SIGKILL);
        }
        throw $error;
    } finally {
        $closed = proc_close($proc);
        $command['exit'] = $status['signaled']
            ? -$status['termsig']
            : ($status['exitcode'] >= 0 ? $status['exitcode'] : $closed);
        rewind($stream);
        $digest = hash_init('sha256');
        hash_update_stream($digest, $stream);
        $command['stdoutSha256'] = hash_final($digest);
        if (isset($command['interrupted']) && $log === null) {
            $command['log'] = 'interrupted-' . bin2hex(random_bytes(8)) . '.log';
            $file = fopen("$out/{$command['log']}", 'xb');
            rewind($stream);
            stream_copy_to_stream($stream, $file);
            fclose($file);
        }
    }
    fseek($stream, $log === null ? 0 : max(0, ftell($stream) - 8192));
    $result = stream_get_contents($stream);
    fclose($stream);
    return trim($result);
}
