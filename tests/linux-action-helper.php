#!/usr/bin/php
<?php

declare(strict_types=1);

function expectAction(bool $ok): void
{
    if (!$ok) {
        file_put_contents(dirname(__DIR__) . '/invalid-call', basename(__FILE__) . "\n", FILE_APPEND);
        throw new RuntimeException('Invalid test service invocation');
    }
}

$home = getenv('HOME');
if (__DIR__ !== "$home/bin" || !is_file("$home/fixture") || getenv('PATH') !== __DIR__) {
    exit(2);
}
pcntl_alarm(8);
$name = basename(__FILE__);
$mode = file_get_contents("$home/mode");
$action = getenv('SURFACE_OPERATION_PROBE');
$args = array_slice($argv, 1);
file_put_contents("$home/calls", json_encode([$name, $mode, $args], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
if ($mode === 'failed' && $name !== 'espeak-ng') {
    exit(1);
}
switch ($name) {
    case 'xdg-open':
        expectAction(count($args) === 1);
        if (!str_starts_with($args[0], 'https://')) {
            $doc = $args[0];
            expectAction(
                dirname($doc, 2) === $home && realpath($doc) === $doc && (fileperms(dirname($doc)) & 0777) === 0700,
            );
            expectAction(copy($doc, "$home/" . basename($doc)));
        }
        break;
    case 'nmcli':
        if ($args === ['-t', '-f', 'CONNECTIVITY', 'general']) {
            echo "$mode\n";
        } elseif ($args === ['-t', '-f', 'TYPE,STATE,DEVICE', 'device', 'status']) {
            echo "loopback:connected:lo\nethernet:disconnected:eth0\n";
            if ($mode !== 'none') {
                echo "wifi:connected:wlan0\nwireguard:connected:vpn0\nwifi:connected:wlan1\n";
            }
        } else {
            expectAction(
                count($args) === 5 && array_slice($args, 0, 4) === ['-g', 'GENERAL.METERED', 'device', 'show'],
            );
            echo
                $mode === 'unknown' ? 'unknown' : ($mode === 'portal' && $args[4] === 'vpn0' ? 'yes (guessed)' : 'no'),
                "\n";
        }
        break;
    case 'ffmpeg':
        if ($args === ['-version']) {
            exit((int) ($mode === 'missing'));
        }
        expectAction(
            $action === 'camera'
            && ($args[6] ?? '') === 'v4l2'
            && $args[7] === '-i'
            && str_starts_with($args[8], '/dev/video'),
        );
        $target = end($args);
        expectAction(
            dirname($target) === "$home/data/dev.surfacephp.actions"
            && str_ends_with($target, '.jpg')
            && !is_link($target),
        );
        if ($mode === 'capture-error' || $mode === 'empty') {
            exit((int) ($mode === 'capture-error'));
        }
        $small = in_array('-vf', $args, true);
        if ($mode === 'ok' && $small) {
            expectAction($args[count($args) - 2] === "scale='min(iw,640)':-2");
        }
        $sample = file_get_contents("$home/small.jpg");
        expectAction(in_array($mode, ['invalid', 'truncated', 'ok'], true));
        $bytes = match ($mode) {
            'invalid' => 'not a photo',
            'truncated' => substr($sample, 0, intdiv(strlen($sample), 2)),
            'ok' => $small ? $sample : file_get_contents("$home/full.jpg"),
        };
        expectAction(file_put_contents($target, $bytes) === strlen($bytes));
        break;
    case 'zenity':
        $question = in_array('--question', $args, true);
        expectAction($question ? str_starts_with($action, 'camera') : in_array('--file-selection', $args, true));
        if ($mode === 'cancel') {
            fwrite(STDERR, "GTK diagnostic from fixture\n");
            exit((int) (getenv('ZENITY_CANCEL') ?: 1));
        }
        if ($mode === 'timeout') {
            expectAction($question || in_array('--timeout=300', $args, true));
            exit((int) getenv('ZENITY_TIMEOUT'));
        }
        if ($question) {
            exit((int) in_array($mode, ['no-display', 'missing'], true));
        }
        if ($mode === 'unavailable') {
            exit(1);
        }
        echo
            "$home/",
            match ($mode) {
                'large' => 'large.bin',
                'malformed' => 'malformed',
                'ok' => $action === 'contacts' ? 'sample.vcf' : 'qr.png',
            },
            "\n";
        break;
    case 'espeak-ng':
        expectAction($args === ['--stdin', '-s', '210', '-v', 'en-US']);
        $text = stream_get_contents(STDIN);
        expectAction(in_array($text, ['Fixture Ω', 'Replacement'], true));
        file_put_contents("$home/tts-pids", getmypid() . " $text\n", FILE_APPEND | LOCK_EX);
        if ($mode === 'failed') {
            exit(1);
        }
        fclose(STDERR);
        sleep(10);
        exit(2);
    case 'xdg-email':
    case 'notify-send':
        break;
    default:
        expectAction(false);
}
