<?php

declare(strict_types=1);

// Diagnostic only. The failed profile remains a failure. Read its original
// captures as data; all executable code comes from the checked Git revisions.
require_once __DIR__ . '/../tests/verify-intents.php';
require_once ROOT . '/tests/calendar-window.php';

const OFFLINE_PROPOSAL = '9b7dfb425fe80c0cfd1c90c94b04b366ac379ee5';
const OFFLINE_BASE = 'f45984d0338d9f97a2c7184975a2f5457a9ebc55';
const OFFLINE_SOURCE = 'f92ee338e8303392b08cece3ef944103c6f9e41d';
const OFFLINE_SDK = '08d842f4628ce20038ad858999ef0838697d3e4a435f0bda06ec3b0636c87bfa';
const OFFLINE_RUNTIME = '8b7af750fce2fd97db947eb3da9a78d642bd1b8af03fc38b1d55b2273217eb67';
const OFFLINE_UPLOADS = [
    'android-plugins' => [18264916128, 'f053b353255402ac0ca708ff106b4847b18c1e1c29ea0e9e9b07df7e89cab407'],
    'android-native' => [18263387495, '0098fb9938ecd93432d4af6e7d40e1b0d6c41a1be78c6a3418e3fe67f48733ed'],
    'plugins' => [18263158441, 'ee9696c43831f180366c1b222e885e89b73a4e12497760646ae4d1033750356a'],
    'intents' => [18263408582, 'fefd0dad8e6043ea52bb7510cbfb6c8d4934696d5aae214c3fc25ff794792bf7'],
    'plots' => [18263773101, '95c09c7c3f01dae7f7da8d8ae84064a3dfc87467316dd81db7800d2cb78b3fb2'],
    'display' => [18262842323, '30e144a8c0c256b6762dcc67addfa29e8e0a17a09e39da05d1f094d5a95ecfd7'],
    'picker' => [18263866318, '18c2d3cd81a86d4d0f19cc99b1915acc72c5664964d319e05de436ab9f8904c6'],
];

function openCaptures(string $root): array
{
    $profiles = [];
    foreach (OFFLINE_UPLOADS as $key => [$id, $digest]) {
        $path = "$root/$id.zip";
        $dir = "$root/$key";
        ensure(filesize($path) < (4 << 20) && hash_file('sha256', $path) === $digest, "Changed input: $id");
        rcUnpack($path, $dir, null, new RcStream(1));
        $files = rcInventory($dir, new RcStream());
        echo "$key $id $digest ", count($files), " files\n";
        if (in_array($key, ['android-plugins', 'android-native', 'plugins'], true)) {
            $input = readJson("$dir/input.json");
            $profile = readJson("$dir/profiles/results.json");
            ensure(array_keys($files) === ['input.json', 'profiles/results.json']
                && $input->suite === $key && $input->sha === OFFLINE_SOURCE
                && $input->sdk === OFFLINE_SDK && $profile->sdkSha256 === $input->sdk
                && $input->test === hash_file('sha256', ROOT . '/tests/ci-installed.sh')
                && $input->catalog === 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa'
                && $profile->tests->install->status === 'PASS', 'Different profile');
            $profiles[$key] = $profile;
            continue;
        }
        if ($key === 'picker') {
            $test = $profiles['plugins']->tests->{'profile/documents'};
            $expected = (array) $test->evidence;
            unset($expected['documents/app.log'], $expected['documents/xwayland.log']);
            $expected['documents.log'] = $test->commands[0]->stdoutSha256;
            ensure($test->status === 'PASS' && rcExactMap((object) $files, $expected), 'Different GTK files');
            continue;
        }
        $suite = $key === 'display' ? 'android-native' : 'android-plugins';
        $prefix = $key === 'plots' ? 'features' : 'main';
        $tests = $profiles[$suite]->tests;
        $test = $tests->{"profile/$suite-$prefix"};
        ensure($test->status === ($key === 'intents' ? 'FAIL' : 'PASS'), 'Different archived outcome');
        foreach ($files as $file => $sha) {
            $expected = $file === "$suite-build.json" ? $tests->{"profile/$suite-build"}->manifestSha256 : $test->evidence->$file;
            ensure($expected === $sha, "Unlinked file: $file");
        }
    }
    return $profiles;
}

function offlineCalendar(string $root, object $profile): array
{
    $dir = "$root/intents/android-plugins-main";
    $apps = readJson("$root/intents/android-plugins-build.json");
    $session = readJson("$dir/results.json");
    $calendar = readJson("$dir/intents/calendar.json");
    verifyAndroidPluginProjects($apps);
    rcRefuse(fn() => verifyIntentSession($profile, $session, $apps, OFFLINE_RUNTIME), 'Wrong Android plugin build');
    $case = $session->cases->intents;
    ensure($case->status === 'FAIL' && $case->exit === 1 && count((array) $session->cases) === 8
        && $case->apkSha256 === $apps->intents->apkSha256 && $apps->intents->compressedRuntimeSha256 === OFFLINE_RUNTIME
        && $case->testSha256 === $calendar->driverSha256 && $calendar->driverSha256 === 'dea6bd6e8e5896fbff11feb44f2b8799d492dd19f7ae3572f7ed9ec7e77ff42c'
        && $case->logSha256 === hash_file('sha256', "$dir/intents/test.log")
        && str_ends_with(trim(file_get_contents("$dir/intents/test.log")), 'surface: Timed out: Stable calendar handler')
        && count($calendar->samples) === 20 && !is_file("$dir/intents/Event-result.png"), 'Different Android failure');
    foreach ($session->cases as $name => $row) {
        ensure(file_get_contents("$dir/$name/crashes.txt") === '', "Crash: $name");
        if ($name !== 'intents') rcInstalledCase($row, $apps->{$name === 'providers' ? 'intents' : $name});
    }
    $control = "$root/control.php";
    $code = output(['git', 'show', OFFLINE_BASE . ':tests/calendar-window.php'], ROOT);
    ensure(hash('sha256', $code) === $calendar->parserSha256 && file_put_contents($control, $code) === strlen($code),
        'Different original parser');
    $activity = 'com.google.android.gms/com.google.android.gms.auth.uiflows.addaccount.ErrorActivity';
    $image = "$dir/intents/failure.png";
    [$digest, $text] = intentFrame($image);
    ensure($digest === '5b35473de66bd19abbe0d6d909b88bd73c0ec060275dfc1f67bc8842e069f1e6'
        && textOf(words($image)) === $text && $calendar->first === str_replace('ErrorActivity', 'PreAddAccountActivity', $activity),
        'Different window, OCR or image');
    foreach ($calendar->samples as $i => $sample) {
        ensure($sample->before === $activity && $sample->after === $activity && $sample->result === null
            && !$sample->title && !$sample->empty && $sample->sha256 === $digest
            && hash_file('sha256', "$dir/intents/Event-$i.png") === $digest, 'Different focus or capture');
    }
    $old = output([PHP_BINARY, '-r', 'require $argv[1]; echo json_encode(calendarOutcome($argv[2], $argv[2], $argv[3]));',
        $control, $activity, $text]);
    $outcome = calendarOutcome($activity, $activity, $text);
    ensure($old === 'null' && $outcome === 'account-unreachable', 'Did not reproduce and resolve the missed window');
    $frames = [[$digest, $text]];
    $first = $calendar->samples[0];
    rcRefuse(fn() => verifyIntentHistory('Event', [$first], $frames, $digest));
    $predicted = rcChange($first, ['result' => $outcome]);
    ensure(verifyIntentHistory('Event', [$predicted], $frames, $digest) === $outcome, 'Independent parser disagreement');
    foreach (['Contact', 'Agenda'] as $label) {
        $history = readJson("$dir/intents/$label.json");
        $frames = array_map(fn($i) => intentFrame("$dir/intents/$label-$i.png", $label === 'Contact'), array_keys($history));
        verifyIntentHistory($label, $history, $frames, hash_file('sha256', "$dir/intents/$label-result.png"));
    }
    [, $selected] = intentFrame("$dir/intents/selected.png");
    ensure(preg_match('/\bSurface Probe 555-?0100\b/', $selected) && !str_contains($selected, 'Pending'), 'Wrong contact');
    $local = readJson("$dir/providers/calendar.json");
    foreach (['editor', 'closed', 'Save', 'confirmed'] as $name) $provider[$name] = intentFrame("$dir/providers/$name.png");
    verifyLocalCalendar($local, $provider, file_get_contents("$dir/providers/test.log"));
    echo "Original: 20 identical ErrorActivity frames, timed out. Proposed parser: $outcome. Local provider: 0 then 1.\n";
    return ['original' => 'FAIL', 'oldResult' => null, 'proposalResult' => $outcome,
        'frames' => count($calendar->samples), 'frameSha256' => $digest, 'activity' => $activity, 'local' => $local];
}

function offlineDisplay(string $root, object $profile): void
{
    $dir = "$root/display/android-native-main";
    verifyNativeSession($profile, readJson("$dir/results.json"), readJson("$root/display/android-native-build.json"), OFFLINE_RUNTIME);
    foreach (['adaptive', 'window'] as $key) {
        $start = readJson("$dir/$key/start.json");
        ensure($start->pid === $start->endPid && $start->restored && $start->start === '', 'Changed PID or cleanup');
        $pids[$key] = $start->pid;
    }
    ensure($pids['window'] !== $pids['adaptive'], 'Repeated PID');
    checkDisplayCycles(readJson("$dir/window/cycles.json"), $pids['window']);
    foreach (['window/panes', 'adaptive/initial-empty', 'adaptive/hinge', 'adaptive/fold', 'adaptive/unfolded'] as $key) {
        [, $text] = intentFrame("$dir/$key.png");
        checkDisplayText("$key.png", $text);
    }
    echo "Display: 5 APKs, 6 cases, 6 cycles and 5 rendered states\n";
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
umask(0077);
$root = realpath($argv[1]);
ensure($root === getenv('HOME') && posix_getuid() > 0 && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN')
    && getenv('SURFACE_TEST_LOOPBACK_NS') === readlink('/proc/self/ns/net') && trim(output(['ip', 'route'])) === ''
    && trim(output(['git', 'rev-parse', 'HEAD^'])) === OFFLINE_PROPOSAL
    && trim(output(['git', 'rev-parse', 'HEAD~2'])) === OFFLINE_BASE, 'Expected isolated, pinned replay');
$profiles = openCaptures($root);
$android = $profiles['android-plugins'];
$report = ['producer' => OFFLINE_SOURCE, 'proposal' => OFFLINE_PROPOSAL, 'uploads' => OFFLINE_UPLOADS,
    'sdk' => OFFLINE_SDK, 'runtime' => OFFLINE_RUNTIME, 'calendar' => offlineCalendar($root, $android)];
$report['plots'] = verifyAndroidComponents("$root/plots", $android, OFFLINE_RUNTIME)['bars'];
offlineDisplay($root, $profiles['android-native']);
$inputs = readJson("$root/picker/documents/inputs.json");
ensure($inputs->hostSha256 === '6a9835b93e71979406699de49df9af1cbf334b948e06970d83b2b017ad2bd818'
    && $inputs->filesSha256 === '84a62db8e386e767db932ed6dce0b8ea7dd286aee500f25d1dbd50e13613e7a9'
    && $inputs->probeSha256 === hash_file('sha256', ROOT . '/tests/linux-documents.php')
    && $inputs->rowsSha256 === hash_file('sha256', ROOT . '/tests/document-rows.php')
    && $inputs->pointerSha256 === hash_file('sha256', ROOT . '/tests/x11/src/main.rs')
    && $inputs->appSha256 === hash_file('sha256', ROOT . '/tests/runtime/plugin-extensions/app.php'), 'Different GTK inputs');
$report['picker'] = verifyDocumentScreens("$root/picker/documents");
ensure(count($report['picker']['labels']) === 14 && count($report['picker']['selection']) === 4, 'Wrong picker cases');
writeJson("$root/replay.json", $report);
echo "PASS: calendar diagnostic, contact, IME, plots, display and GTK. SHA-256: ", hash_file('sha256', "$root/replay.json"), "\n";
