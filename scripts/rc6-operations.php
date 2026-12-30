<?php
declare(strict_types=1);

require_once getcwd() . '/tests/local-release.php';
require_once getcwd() . '/tests/process.php';

const OPS_PACKAGES = [
    'background-tasks', 'biometrics', 'camera', 'clipboard', 'device', 'editor', 'force-update', 'network',
    'permissions', 'photos', 'push', 'rich-editor', 'shortcuts', 'speech', 'terminal', 'text-to-speech',
];
const OPS_CATALOG = 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa';

function operationsPackages(string $project, string $entry, string $catalog): array
{
    $budget = new RcStream();
    ensure($budget->digest($catalog) === OPS_CATALOG, 'Different kit catalog');
    $entries = (array) readJson($catalog)->packages;
    $pins = $packages = [];
    foreach (OPS_PACKAGES as $slug) {
        $name = "surfacephp/$slug";
        $part = $entries[$name];
        $pins[$name] = $part->version;
        $path = "$project/.surface/local/packages/$slug-$part->version.zip";
        ensure($budget->digest($path) === $part->sha256, "Changed ZIP: $slug");
        $zip = new ZipArchive();
        ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, "Invalid ZIP: $slug");
        $files = [];
        try {
            foreach (rcZipMembers($zip, true) as $rel => [$index]) {
                $files[$rel] = rcZipDigest($zip, $index, $budget);
            }
        } finally {
            $zip->close();
        }
        ksort($files);
        ensure(localSnapshot("$project/vendor/$name") === $files, "Installed files differ: $slug");
        $shipped = localSnapshot(dirname($entry) . "/vendor/$name");
        ensure($shipped !== [] && !array_diff_assoc($shipped, $files), "Changed exported files: $slug");
        foreach ($files as $rel => $sha) {
            if (str_starts_with($rel, 'src/') && str_ends_with($rel, '.php')) {
                ensure(($shipped[$rel] ?? null) === $sha, "Missing exported API: $slug");
            }
        }
        $packages[$slug] = ['version' => $part->version, 'zip' => $part->sha256,
            'installed' => count($files), 'exported' => count($shipped)];
    }
    localPins($project, '1.0.0-rc.6', $pins);
    return $packages;
}

// The application sends only assertion outcomes, typed capability flags, and
// a digest of its random synthetic clipboard marker. No clipboard bytes or
// network addresses are copied to the workflow log or uploaded.
function operationsEvents(string $target, int $pass, array $events): string
{
    $expected = array_fill_keys([
        'invalid-build', 'invalid-task', 'invalid-delay', 'invalid-cancel', 'invalid-pin',
        'schedule', 'replace', 'cancel', 'cancel-again', 'empty', 'enqueue', 'consumed', 'write',
        'idle', 'stop', 'still-idle', 'ids', 'take', 'take-again', 'pin-unavailable', 'no-shortcut',
        'network-1', 'network-2', 'written', 'reset', 'done-native',
    ], true);
    foreach (['editor', 'rich', 'terminal', 'speech', 'photos', 'picker', 'push', 'thread'] as $key) {
        $expected[$key] = $expected["done-$key"] = true;
    }
    if ($pass === 1) {
        $expected['persist'] = true;
    }
    $expected += ['device' => match ($target) {
        'windows-x64' => 'windows', 'macos-arm64' => 'macos',
    }, 'restored' => $pass === 1 ? [] : [391], 'due' => [390], 'update-1' => false,
        'update-42' => false, 'update-43' => true];
    $values = [];
    foreach ($events as $row) {
        ensure(is_array($row) && array_is_list($row) && count($row) === 3 && is_string($row[0])
            && $row[1] === true && !array_key_exists($row[0], $values), 'Invalid or duplicate callback');
        $values[$row[0]] = $row[2];
    }
    foreach (['access', 'camera', 'bio'] as $group) {
        foreach ([1, 2] as $n) {
            $key = "$group-$n";
            ensure(is_bool($values[$key] ?? null), "Missing capability: $key");
            $expected[$key] = $values[$key];
        }
        ensure($values["$group-1"] === $values["$group-2"], "Unstable capability: $group");
    }
    ensure(is_string($values['read'] ?? null) && preg_match('/^[0-9a-f]{64}$/D', $values['read']), 'Missing clipboard proof');
    $expected['read'] = $values['read'];
    foreach ([
        ['restored', 'schedule', 'replace', 'cancel', 'cancel-again', 'empty', 'enqueue', 'due', 'consumed',
            ...($pass === 1 ? ['persist'] : []), 'update-42', 'update-43', 'update-1', 'write', 'read',
            'idle', 'stop', 'still-idle', 'ids', 'take', 'take-again', 'pin-unavailable', 'no-shortcut',
            'network-1', 'access-1', 'camera-1', 'bio-1', 'network-2', 'access-2', 'camera-2', 'bio-2', 'done-native'],
        ['written', 'reset', 'terminal', 'done-terminal'],
    ] as $order) {
        ensure(array_values(array_intersect(array_keys($values), $order)) === $order, 'Incorrect callback order');
    }
    ksort($expected);
    ksort($values);
    ensure($expected === $values, 'Missing, unexpected or incorrect desktop observations');
    return $values['read'];
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
ensure(getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_REPOSITORY') === 'SurfacePHP/surface'
    && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN'), 'Disposable runner without credentials required');
if ($argc === 2 && $argv[1] === '--packages') {
    echo implode("\n", OPS_PACKAGES), "\n";
    exit;
}
$target = match (PHP_OS_FAMILY) {
    'Windows' => 'windows-x64', 'Darwin' => 'macos-arm64',
};
$root = realpath(getenv('RUNNER_TEMP') . '/rehearsal');
$kit = "$root/clean/SurfacePHP-1.0.0-rc.6-$target";
$input = readJson("$root/input.json");
$pin = readJson(__DIR__ . '/rc6-deliveries.json')->$target;
ensure($root && $input->platform === $target && $input->archive->sha256 === $pin->archive
    && !file_exists($kit) && !file_exists("$root/Project") && !file_exists("$root/sdk"), 'Isolate the build first');
$exe = realpath($root . ($target === 'windows-x64' ? '/Export/app.exe' : '/Export.app/Contents/MacOS/surface'));
$entry = realpath($argv[1]);
$fixture = hash_file('sha256', __DIR__ . '/rc6-operations-app.php');
$binary = hash_file('sha256', $exe);
ensure($entry && str_starts_with($entry, $root . DIRECTORY_SEPARATOR . 'Export')
    && hash_file('sha256', $entry) === $fixture, 'Wrong exported app');
$packages = operationsPackages("$root/Project-moved", $entry, "$kit-moved/catalog/catalog.json");
echo 'Verified ', count($packages), " installed and exported packages from the pinned catalog\n";
$env = getenv();
$home = "$root/profile";
directory($home);
foreach (['HOME', 'LOCALAPPDATA', 'APPDATA', 'SURFACE_DATA_DIR'] as $key) {
    $env[$key] = $home;
}
unset($env['SURFACE_LOCAL_RELEASE'], $env['SURFACE_INSTALL_DIR'], $env['SURFACE_APP_BUILD']);
$launches = [];
foreach ([1, 2] as $pass) {
    $out = "$root/pass-$pass";
    directory($out);
    $env['RC6_OUTPUT'] = $out;
    $env['RC6_PASS'] = (string) $pass;
    try {
        [$exit] = testProcess([$exe], 65, $root, $env, false);
        ensure($exit === 0, "Standalone exit: $exit");
    } finally {
        $file = "$out/events.jsonl";
        $events = [];
        if (is_file($file) && filesize($file) < 16384) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
                $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $events[] = $event;
                if (is_string($event[0]) && preg_match('/^[a-z0-9-]+$/D', $event[0])) {
                    echo "$pass $event[0] ", $event[1] === true ? "PASS\n" : "FAIL\n";
                }
            }
        }
    }
    $marker = operationsEvents($target, $pass, $events);
    ensure(!isset($first) || $marker !== $first, 'Reused clipboard value');
    $first = $marker;
    $launches[] = compact('pass', 'events', 'exit');
    echo "PASS $target launch $pass: ", count($events), " observations\n";
}
ensure(hash_file('sha256', $entry) === $fixture && hash_file('sha256', $exe) === $binary, 'Export changed');
$validator = hash_file('sha256', __FILE__);
$result = compact('target', 'fixture', 'binary', 'packages', 'launches', 'validator');
testReport("$root/operations.json", $result);
echo 'PASS operations ', hash_file('sha256', "$root/operations.json"), "\n";
