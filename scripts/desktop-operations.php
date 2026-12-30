<?php
declare(strict_types=1);

require_once __DIR__ . '/../tests/local-release.php';
require_once __DIR__ . '/../tests/process.php';
require_once __DIR__ . '/rc-components.php';

const OPS_PACKAGES = [
    'background-tasks', 'biometrics', 'camera', 'clipboard', 'device', 'editor', 'force-update', 'network',
    'permissions', 'photos', 'push', 'rich-editor', 'shortcuts', 'speech', 'terminal', 'text-to-speech',
];

function operationsSelection(string $name): array
{
    return match ($name) {
        'info' => ['app-info'],
        'components' => COMPONENT_PACKAGES,
        'operations' => OPS_PACKAGES,
    };
}

function operationsPackages(string $project, string $entry, string $catalog, array $selection): array
{
    $budget = new RcStream();
    $index = readJson($catalog);
    $versions = readJson(__DIR__ . '/component-versions.json');
    ensure($index->sdk === $versions->sdk && count((array) $index->packages) === 85, 'Different kit catalog');
    $entries = (array) $index->packages;
    $pins = $packages = [];
    foreach ($selection as $slug) {
        $name = "surfacephp/$slug";
        $part = $entries[$name];
        $pins[$name] = $part->version;
        ensure($part->version === $versions->plugins->$slug, "Different package version: $slug");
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
    localPins($project, $versions->sdk, $pins);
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

function desktopInfoResult(string $out, string $home, int $pass, string $fixture): array
{
    $row = readJson("$out/info.json");
    ensure(count($row->ids) === 2 && count(array_unique($row->ids)) === 2
        && array_all($row->ids, static fn($id) => is_string($id) && $id !== '')
        && count((array) $row->events) === 2, 'Wrong AppInfo callbacks');
    $dir = $row->events->directory;
    $normalize = static fn(string $path) => str_replace('\\', '/', $path);
    ensure(is_string($dir) && str_starts_with($normalize($dir), $normalize($home) . '/')
        && !in_array('..', explode('/', $normalize($dir)), true), 'Unexpected app profile');
    directory($dir);
    ensure(str_starts_with($normalize(realpath($dir)), $normalize(realpath($home)) . '/'), 'Escaped app profile');
    $file = "$dir/observed";
    if ($pass === 1) {
        ensure(!file_exists($file) && file_put_contents($file, $fixture) === 64, 'Cannot create app marker');
    } else {
        ensure(file_get_contents($file) === $fixture && unlink($file), 'Cannot recover and delete app marker');
    }
    return ['current' => $row->events->current, 'storage' => $pass === 1 ? 'created' : 'restored and removed'];
}

function desktopLaunch(string $exe, string $root, string $out, array $env, int $pass): array
{
    $env['SURFACE_TEST_OUTPUT'] = $out;
    $env['SURFACE_TEST_PASS'] = (string) $pass;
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
    return compact('pass', 'events', 'exit');
}

function desktopExport(string $root, string $target, string $name, array $input): array
{
    $project = "$root/project-$name";
    $export = "$root/export-$name";
    $bundle = $target === 'macos-arm64' ? "$export.app/Contents/Resources" : $export;
    $exe = match ($target) {
        'windows-x64' => "$bundle/app.exe",
        'macos-arm64' => "$export.app/Contents/MacOS/surface",
        'linux-x64' => "$bundle/surface",
    };
    $entry = "$bundle/app/app.php";
    $fixture = hash_file('sha256', ROOT . "/tests/runtime/desktop-$name/app.php");
    $binary = hash_file('sha256', $exe);
    ensure(!file_exists($project) && hash_file('sha256', $entry) === $fixture, 'Wrong exported app');
    $packages = operationsPackages("$project-moved", $entry, "$root/kit-moved/catalog/catalog.json", operationsSelection($name));
    echo 'Verified ', count($packages), " installed and exported packages from the pinned catalog\n";
    $metadata = readJson("$bundle/app-info.json");
    $env = getenv();
    unset($env['SURFACE_INSTALL_DIR'], $env['SURFACE_LOCAL_RELEASE']);
    $home = "$root/profile-$name";
    directory($home);
    foreach (['HOME', 'LOCALAPPDATA', 'APPDATA', 'SURFACE_DATA_DIR'] as $key) {
        $env[$key] = $home;
    }
    $env['XDG_DATA_HOME'] = "$home/data";
    $launches = [];
    foreach ([1, 2] as $pass) {
        $out = "$root/$name-$pass";
        directory($out);
        $launch = desktopLaunch($exe, $root, $out, $env, $pass);
        if ($name === 'info') {
            ensure($launch['events'] === [], 'Unexpected operations in info application');
            $launch += desktopInfoResult($out, $home, $pass, $fixture);
            echo "Observed $target AppInfo $pass: ", json_encode($launch['current'], JSON_THROW_ON_ERROR), "\n";
        } elseif ($name === 'components') {
            ensure($launch['events'] === [], 'Unexpected operations in component application');
            $launch['components'] = readJson("$out/components.json");
            $proof = rcComponents($launch['components'], explode('-', $target)[0], $pass);
            echo "PASS $target components $pass: ", json_encode($proof, JSON_THROW_ON_ERROR), "\n";
        } else {
            $marker = operationsEvents($target, $pass, $launch['events']);
            ensure(!isset($first) || $marker !== $first, 'Reused clipboard value');
            $first = $marker;
            echo "PASS $target launch $pass: ", count($launch['events']), " observations\n";
        }
        $launches[] = $launch;
    }
    ensure(hash_file('sha256', $entry) === $fixture && hash_file('sha256', $exe) === $binary, 'Export changed');
    $validator = hash_file('sha256', __FILE__);
    return $input + compact('target', 'fixture', 'binary', 'packages', 'launches', 'validator', 'metadata');
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
ensure(getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_REPOSITORY') === 'SurfacePHP/surface'
    && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN'), 'Disposable runner without credentials required');
if ($argc === 3 && $argv[1] === '--packages') {
    echo implode("\n", operationsSelection($argv[2])), "\n";
    exit;
}
ensure($argc === 2 && $argv[1] === '--launch', 'Expected isolated export');
$target = match (PHP_OS_FAMILY) {
    'Windows' => 'windows-x64', 'Darwin' => 'macos-arm64', 'Linux' => 'linux-x64',
};
$root = realpath(getenv('RUNNER_TEMP') . '/standalone');
ensure($root && !file_exists("$root/kit") && !file_exists("$root/sdk") && getenv('SURFACE_APP_BUILD') === '999',
    'Move the installer and SDK first');
$budget = new RcStream();
$catalog = $budget->digest("$root/kit-moved/catalog/catalog.json");
ensure($catalog === trim(file_get_contents("$root/sdk-moved/catalog.sha256")), 'Wrong installed catalog');
$sdk = $budget->digest("$root/kit-moved/surface-sdk-$target.zip");
$exporter = hash_file('sha256', ROOT . '/tests/desktop-export.ps1');
foreach ($target === 'linux-x64' ? ['info', 'components'] : ['info', 'operations', 'components'] as $name) {
    $result = desktopExport($root, $target, $name, compact('sdk', 'catalog', 'exporter'));
    $file = ROOT . "/artifacts/desktop-$name.json";
    testReport($file, $result);
    echo "Recorded $name ", hash_file('sha256', $file), "\n";
}
