<?php

declare(strict_types=1);

require __DIR__ . '/android.php';
[, $serial, $port, $apk, $work, $framework] = $argv;
ensure(
    in_array($framework, ['symfony', 'laravel', 'webplain'], true) && $serial === 'emulator-5560' && $port === '5038',
    'Expected private emulator',
);
android("dev.surfacephp.$framework", $work, $serial, $port);
directory($work);
function findControl(string $label, bool $tap = false, bool $picker = false): void
{
    until(
        function () use ($label, $tap, $picker) {
            foreach (nodes() as $node) {
                if ($picker ? !str_ends_with($node['package'], '.documentsui') : $node['package'] !== PACKAGE) {
                    continue;
                }
                $text = $node['text'] ?: $node['content-desc'];
                ensure(!str_contains($text, 'Fatal error'), $text);
                if ($label === 'Save' ? strcasecmp($text, 'save') === 0 : stripos($text, $label) !== false) {
                    if ($tap) {
                        tapNode($node);
                    }
                    return true;
                }
            }
            if ($picker) {
                return false;
            }
            $rows = screen('web-failure');
            if (!$tap) {
                return str_contains(str_replace(' ', '', textOf($rows)), str_replace(' ', '', $label));
            }
            if ($point = position($rows, $label)) {
                tap(...$point);
                return true;
            }
            return false;
        },
        $label,
        40,
    );
}

function startWeb(): void
{
    deviceShell('am', 'start', '-W', '-n', PACKAGE . '/dev.surfacephp.web.WebActivity');
}

adb('install', '-r', $apk);
if (getenv('SURFACE_ANDROID_TEST_WORK') && is_file(dirname($apk) . '/results.json')) {
    writeJson(ARTIFACTS . '/installed.json', installedAndroidBuild($apk));
}
deviceShell('pm', 'clear', PACKAGE);
try {
    startWeb();
    if ($framework === 'webplain') {
        findControl('Frontend JavaScript ready');
        capture('first-launch');
        $input = until(
            function () {
                foreach (nodes() as $node) {
                    if ($node['package'] === PACKAGE && $node['class'] === 'android.widget.EditText') {
                        return $node;
                    }
                }
                return null;
            },
            'Message input',
            20,
        );
        tapNode($input);
        deviceShell('input', 'text', 'localform');
        pressKey('KEYCODE_ENTER');
        findControl('Saved: localform');
        findControl('Submissions: 1');
        capture('submitted');
        echo "Plain PHP: local JavaScript, CSRF, redirect and session passed\n";
        return;
    }
    findControl('Count: 0');
    capture('first-launch');
    findControl('Increment', true);
    findControl('Count: 1');
    findControl('Passcode', true);
    deviceShell('input', 'text', '1234');
    pressKey('KEYCODE_ENTER');
    findControl('Alice');
    deviceShell('am', 'start', '-W', '-a', 'android.intent.action.MAIN', '-c', 'android.intent.category.HOME');
    deviceShell('am', 'force-stop', PACKAGE);
    startWeb();
    findControl('Alice');
    findControl('Restored profile');
    capture('restored');
    findControl('Increment', true);
    findControl('Count: 2');
    if ($framework === 'laravel') {
        findControl('Advance', true);
        findControl('Livewire: 1');
    }
    findControl('Draft', true);
    $expected = '';
    foreach (['sur', 'face', 'php'] as $part) {
        deviceShell('input', 'text', $part);
        $expected .= $part;
        findControl("Preview: $expected");
    }
    findControl('Save', true);
    findControl('Saved: surfacephp');
    findControl('Verify', true);
    findControl('Uploads passed');
    capture('uploads');
    foreach (['Export' => 'csv', 'Report' => 'pdf'] as $link => $suffix) {
        findControl($link, true);
        findControl('Save', true, true);
        $path = "/sdcard/Download/$framework.$suffix";
        echo "Checking $path\n";
        until(
            function () use ($path, $suffix, $work) {
                $data = adb('exec-out', 'cat', $path);
                if ($suffix === 'csv') {
                    return $data === "user,count\nAlice,2\n";
                }
                if (!str_ends_with($data, "%%EOF\n")) {
                    return false;
                }
                ensure(file_put_contents("$work/report.pdf", $data) === strlen($data), 'Cannot store PDF');
                $text = output(['pdftotext', "$work/report.pdf", '-']);
                file_put_contents("$work/report.txt", $text);
                return str_contains($text, 'Count: 2');
            },
            $path,
            15,
        );
        echo "Verified $path\n";
    }
    echo "$framework: login, restart, session, reactive form, uploads and downloads passed\n";
} finally {
    deviceShell('am', 'force-stop', PACKAGE);
}
