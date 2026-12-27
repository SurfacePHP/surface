#!/usr/bin/php
<?php

declare(strict_types=1);

$home = getenv('HOME');
if (__DIR__ !== "$home/bin" || !is_file("$home/fixture") || getenv('PATH') !== __DIR__) {
    exit(2);
}
pcntl_alarm(8);
if (basename(__FILE__) === 'zenity') {
    if (!in_array('--file-selection', $argv, true) || !in_array('--timeout=300', $argv, true)) {
        exit(2);
    }
    file_put_contents("$home/picker-pid", (string) getmypid());
} elseif (basename(__FILE__) === 'espeak-ng') {
    if (
        array_slice($argv, 1) !== ['--stdin', '-s', '210', '-v', 'en-US']
        || stream_get_contents(STDIN) !== 'Fixture Ω'
    ) {
        exit(2);
    }
    file_put_contents("$home/tts-pids", getmypid() . " Fixture Ω\n", FILE_APPEND);
    fclose(STDERR);
} else {
    exit(2);
}
sleep(10);
exit(1);
