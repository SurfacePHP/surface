#!/usr/bin/php
<?php

declare(strict_types=1);

// Test double for both audio tools. No recording or playback.
function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Invalid speech fixture');
    }
}

$home = getenv('SURFACE_DATA_DIR');
check(is_file("$home/probe") && getenv('PATH') === "$home/bin");
$mode = file_get_contents("$home/mode");
$args = array_slice($argv, 1);
if (basename($argv[0]) === 'ffmpeg') {
    $path = array_pop($args);
    check($args === ['-v', 'error', '-f', 'pulse', '-i', 'default', '-t', '30', '-ac', '1', '-ar', '16000']);
    check(dirname($path, 2) === $home && (fileperms(dirname($path)) & 0777) === 0700);
    file_put_contents($path, 'fixture');
    file_put_contents("$home/pid", (string) getmypid());
    if (in_array($mode, ['close', 'kill'], true)) {
        sleep(12);
        exit(1);
    }
    $read = [STDIN];
    $write = $except = null;
    check(stream_select($read, $write, $except, 12) === 1 && fgets(STDIN) === "q\n");
} else {
    check(basename($argv[0]) === 'whisper-cli');
    $path = $args[3];
    $result = dirname($path) . '/result';
    check($args === ['-m', "$home/model", '-f', $path, '-l', 'en', '-otxt', '-of', $result]);
    check(dirname($path, 2) === $home && file_get_contents($path) === 'fixture');
    file_put_contents("$home/calls", "$mode\n", FILE_APPEND);
    if ($mode === 'failure') {
        exit(1);
    }
    check($mode === 'retry');
    file_put_contents("$result.txt", " Fixture Ω\n");
}
