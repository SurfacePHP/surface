<?php

declare(strict_types=1);

require __DIR__ . '/linux-bus.php';

busFixture($argv, 'portals', ['screenshots', 'location'], function ($work, $bundle, $env, $hashes, $timeout, $folder) {
    $original = "$work/Portal Ω.png";
    copy(ROOT . '/plugins/qr-scanner/native/desktop/code.png', $original);
    chmod($original, 0644);
    $hashes[basename($original)] = hash_file('sha256', $original);
    file_put_contents('bad.png', "\x89PNG\r\n\x1a\ntruncated");
    $large = fopen('large.png', 'xb');
    fwrite($large, file_get_contents($original));
    ensure(ftruncate($large, (32 * 1024 * 1024) + 1), 'Cannot create oversized image');
    fclose($large);
    $cases = [
        'screenshots',
        'location',
        'screen-valid',
        'screen-invalid',
        'screen-oversize',
        'screen-remote',
        'screen-cancel',
        'screen-error+valid',
        'screen-valid+cancel+error+invalid+valid',
        'location-valid',
        'location-cancel',
        'location-invalid',
        'location-error+valid',
        'location-valid+cancel+error+invalid+valid',
        'location-fraction+badtime+valid',
        'screen-shutdown',
        'location-shutdown',
        ...($timeout ? ['location-timeout+valid', 'screen-timeout+valid'] : []),
    ];
    $report = ['platform' => php_uname(), 'cases' => [], 'hashes' => $hashes];
    foreach ($cases as $case) {
        file_put_contents('events', '');
        clearstatcache();
        if (file_exists('pending')) {
            unlink('pending');
        }
        $data = "$work/data/$case";
        $config = ['SURFACE_OPERATION_PROBE' => $case, 'XDG_DATA_HOME' => $data] + $env;
        $expected = [];
        if (str_contains($case, '-')) {
            [$kind, $steps] = explode('-', $case, 2);
            foreach (explode('+', $steps) as $step) {
                array_push($expected, ...$kind === 'screen' ? ["screen:$step"] : ['create', "location:$step", 'close']);
                if (in_array($step, ['shutdown', 'timeout'], true)) {
                    $expected[] = 'disconnect';
                }
            }
        }
        $item = ['status' => 'FAIL', 'expected' => $expected];
        $start = hrtime(true);
        try {
            [$code, $out, $err] = testProcess(
                ["$bundle/surface", '--check'],
                str_contains($case, 'timeout') ? 80 : 9,
                $work,
                $config,
                false,
            );
            file_put_contents("$folder/$case.log", $err . $out);
            if (in_array('disconnect', $expected, true)) {
                until(
                    fn() => in_array('disconnect', file('events', FILE_IGNORE_NEW_LINES), true),
                    'portal disconnect',
                    1,
                    20000,
                );
            }
            $answer = json_decode($out, flags: JSON_THROW_ON_ERROR)->root->props->text;
            ensure($code === 0 && $answer === "$case verified", 'Unexpected response');
            $item['answer'] = $answer;
            $item['events'] = file('events', FILE_IGNORE_NEW_LINES);
            ensure($item['events'] === $expected, 'Unexpected portal events');
            $elapsed = (hrtime(true) - $start) / 1e9;
            ensure(!str_contains($case, 'timeout') || $elapsed >= 59.9 && $elapsed <= 65, 'Deadline mismatch');
            ensure(!str_contains($case, 'shutdown') || $elapsed <= 4, 'Slow teardown');
            if (is_dir($data)) {
                foreach (filesIn($data) as $name => $file) {
                    ensure(!str_ends_with($name, '.png'), 'Retained application PNG');
                }
            }
            $item['status'] = 'PASS';
        } catch (Throwable $error) {
            $item['failure'] = $error->getMessage();
        }
        $item['events'] ??= file('events', FILE_IGNORE_NEW_LINES);
        $item['seconds'] = round((hrtime(true) - $start) / 1e9, 2);
        $report['cases'][$case] = $item;
        writeJson("$folder/results.json", $report);
        echo "$case {$item['status']} ", implode(',', $item['events']), "\n";
    }
    ensure(!in_array('FAIL', array_column($report['cases'], 'status'), true), 'Portal checks failed');
});
