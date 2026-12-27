<?php

declare(strict_types=1);

require __DIR__ . '/linux-bus.php';

busFixture($argv, 'biometrics', ['biometrics'], function ($work, $bundle, $env, $hashes, $timeout) {
    echo 'SHA-256: ', json_encode($hashes, JSON_THROW_ON_ERROR), "\n";
    mkdir("$work/tools", 0700);
    file_put_contents("$work/tools/zenity", <<<'SH'
        #!/bin/sh
        [ "$1:$2" = "--question:--timeout=30" ] || exit 3
        case "$PROBE_CONFIRM" in
          cancel) exit "$ZENITY_CANCEL" ;;
          escape) exit "$ZENITY_ESC" ;;
          timeout) exit "$ZENITY_TIMEOUT" ;;
          error) exit 1 ;;
          confirm) exit 0 ;;
          *) exit 2 ;;
        esac
        SH);
    chmod("$work/tools/zenity", 0700);
    $env['PATH'] = "$work/tools:" . $env['PATH'];
    $cases = [
        ['empty', 'confirm', 'Invalid', 'Bad titles rejected'],
        ['absent', 'confirm', 'Unavailable', 'Unavailable twice'],
        ['empty', 'confirm', 'Unavailable', 'Unavailable twice'],
        ['match', 'cancel', 'Unlock', 'Cancelled'],
        ['match', 'escape', 'Unlock', 'Cancelled'],
        ['match', 'timeout', 'Failure', 'Provider error'],
        ['match', 'error', 'Failure', 'Provider error'],
        ['match', 'confirm', 'Unlock', 'Match'],
        ['no-match', 'confirm', 'Unlock', 'Cancelled'],
        ['failure', 'confirm', 'Failure', 'Provider error'],
        ['disconnected', 'confirm', 'Failure', 'Provider error'],
        ['unknown-error', 'confirm', 'Failure', 'Provider error'],
        ...($timeout ? [['timeout', 'confirm', 'Failure', 'Provider error']] : []),
        ['match', 'confirm', 'Unlock', 'Match'],
    ];
    $failed = [];
    foreach ($cases as [$mode, $prompt, $cmd, $expected]) {
        file_put_contents('events', '');
        file_put_contents('mode', $mode);
        $config = ['SURFACE_OPERATION_PROBE' => $cmd, 'PROBE_CONFIRM' => $prompt] + $env;
        if ($mode === 'absent') {
            $config['DBUS_SYSTEM_BUS_ADDRESS'] = "unix:path=$work/absent";
        }
        $trace = [];
        if ($cmd !== 'Invalid' && $mode !== 'absent') {
            $trace = array_merge(...array_fill(0, $mode === 'empty' ? 5 : 2, ['reader', 'fingers']));
            if ($mode !== 'empty' && $prompt === 'confirm') {
                array_push($trace, 'claim', 'start');
                if ($mode !== 'failure') {
                    if ($mode !== 'timeout') {
                        array_push($trace, 'verify-retry-scan', "verify-$mode");
                    }
                    $trace[] = 'stop';
                }
                $trace[] = 'release';
            }
        }
        [$code, $out, $err] = testProcess(["$bundle/surface", '--check'], 45, $work, $config, false);
        $events = file('events', FILE_IGNORE_NEW_LINES);
        $ok = $code === 0 && $events === $trace && (json_decode($out)->root->props->text ?? null) === $expected;
        echo "$mode $prompt $cmd $expected ", implode(',', $events), $ok ? " PASS\n" : " FAIL\n";
        if (!$ok) {
            $failed[] = "$mode $prompt $cmd " . substr($err, -240);
        }
    }
    ensure(!$failed, implode("\n", $failed));
});
