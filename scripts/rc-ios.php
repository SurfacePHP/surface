<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-archive.php';
require_once __DIR__ . '/rc-components.php';
require_once __DIR__ . '/android-version.php';
require_once __DIR__ . '/package-catalog.php';
require_once ROOT . '/tests/ios-simulator.php';

const RC_IOS_OPS = ['device' => 'info', 'camera' => 'isAvailable', 'biometrics' => 'isAvailable', 'permissions' => 'status',
    'network' => 'status', 'force_update' => 'check', 'ble' => 'state', 'nfc' => 'available', 'text_to_speech' => 'isSpeaking',
    'screenshots' => 'isProtected', 'background_tasks' => 'drain', 'shortcuts' => 'ids'];
const RC_IOS_PROJECT = 'surface-app/app/project/';
const RC_IOS_LAUNCHER = RC_IOS_PROJECT . 'app.php';
const RC_IOS_TRANSPORT = 'surface-app/src/PreviewTransport.php';
const RC_IOS_CONNECTION = 'surface-app/src/PreviewConnection.php';
const RC_IOS_PROBE = RC_IOS_PROJECT . 'probe.php';

function rcIosClasses(): array
{
    $names = [];
    foreach (RC_IOS_OPS as $key => $method) {
        $class = str_replace('_', '', ucwords($key, '_'));
        $names[$key] = "Surface\\$class\\$class";
    }
    return $names;
}

function rcProbeLauncher(): string
{
    return hash('sha256', file_get_contents(ROOT . '/apps/surface-go/app.php') . "\nrequire __DIR__ . '/probe.php';\n");
}

function rcIosUuid(string $bytes): string
{
    ensure(strlen($bytes) >= 32, 'Truncated Mach-O header');
    [, $magic, $cpu, , $kind, $count, $length] = unpack('V8', $bytes);
    $end = 32 + $length;
    ensure($magic === 0xfeedfacf && $cpu === 0x0100000c && $kind === 2 && $end <= strlen($bytes)
        && $count > 0 && $count <= 4096, 'Expected a thin ARM64 Mach-O executable');
    $ids = $platforms = [];
    $pos = 32;
    for ($i = 0; $i < $count; ++$i) {
        ensure($pos + 8 <= $end, 'Truncated load command');
        [, $tag, $size] = unpack('V2', $bytes, $pos);
        ensure($size >= 8 && $size % 8 === 0 && $pos + $size <= $end, 'Invalid load command');
        if ($tag === 0x1b) {
            ensure($size === 24, 'Invalid LC_UUID');
            $ids[] = implode('-', unpack('H8a/H4b/H4c/H4d/H12e', $bytes, $pos + 8));
        } elseif ($tag === 0x32) {
            ensure($size >= 24, 'Invalid LC_BUILD_VERSION');
            $platforms[] = unpack('V', $bytes, $pos + 8)[1];
        }
        $pos += $size;
    }
    ensure($pos === $end && count($ids) === 1 && $platforms === [7], 'Expected one iOS Simulator build');
    return $ids[0];
}

function rcIosInfo(string $bytes): array
{
    if (str_starts_with($bytes, 'bplist00')) {
        $work = temporary(sys_get_temp_dir(), 'surface-plist-');
        try {
            $path = "$work/Info.plist";
            file_put_contents($path, $bytes);
            $bytes = output(PHP_OS_FAMILY === 'Darwin' ? ['/usr/bin/plutil', '-convert', 'xml1', '-o', '-', $path]
                : ['plistutil', '-i', $path, '-f', 'xml']);
        } finally {
            removeTree($work);
        }
    }
    $doc = new DOMDocument();
    ensure(!str_contains($bytes, '<!ENTITY') && $doc->loadXML($bytes, LIBXML_NONET | LIBXML_NOBLANKS)
        && $doc->documentElement->tagName === 'plist' && $doc->documentElement->childElementCount === 1
        && $doc->documentElement->firstElementChild->tagName === 'dict', 'Invalid Info.plist');
    $fields = [];
    for ($key = $doc->documentElement->firstElementChild->firstElementChild; $key; $key = $value->nextElementSibling) {
        $value = $key->nextElementSibling;
        ensure($key->tagName === 'key' && $value && !array_key_exists($key->textContent, $fields), 'Invalid plist key');
        $field = $key->textContent;
        $fields[$field] = null;
        if (in_array($field, ['CFBundleSupportedPlatforms', 'UIDeviceFamily'], true)) {
            ensure($value->tagName === 'array', 'Expected a plist array');
            $fields[$field] = [];
            for ($node = $value->firstElementChild; $node; $node = $node->nextElementSibling) {
                $numeric = $field === 'UIDeviceFamily';
                ensure($node->tagName === ($numeric ? 'integer' : 'string') && (!$numeric || ctype_digit($node->textContent)),
                    'Unexpected platform or device family');
                $fields[$field][] = $numeric ? (int) $node->textContent : $node->textContent;
            }
        } elseif ($value->tagName === 'string') {
            $fields[$field] = $value->textContent;
        }
    }
    return $fields;
}

function rcIosPackages(ZipArchive $zip, string $prefix, object $pins, array $hashes): array
{
    $expected = $packages = $installed = [];
    $vendor = $prefix . 'vendor/surfacephp/';
    foreach (stockGoPackages((array) $pins->plugins) as $slug => $version) {
        $packages["surfacephp/$slug"] = $version;
        $root = ROOT . "/plugins/$slug";
        foreach (packageSources($root, readJson("$root/composer.json")) as $name => $file) {
            $expected["$vendor$slug/$name"] = hash_file('sha256', $file);
        }
    }
    $rows = json_decode($zip->getFromName($prefix . 'vendor/composer/installed.json'), flags: JSON_THROW_ON_ERROR)->packages;
    foreach ($rows as $item) {
        $installed[$item->name] = $item->version;
    }
    ksort($installed);
    ksort($packages);
    ensure(count($rows) === 33 && $installed === $packages, 'Unexpected Go package versions');
    $actual = array_filter($hashes, fn($name) => str_starts_with($name, $vendor), ARRAY_FILTER_USE_KEY);
    ksort($actual);
    ksort($expected);
    ensure($actual === $expected, 'Different Go plugin sources');
    return ['packages' => $packages, 'files' => count($expected)];
}

function rcIosBundle(string $path, object $pins, bool $go, array $resources): array
{
    $folder = 'SurfacePHP.app/';
    $name = $go ? 'go' : 'counter';
    $source = ROOT . ($go ? '/apps/surface-go' : '/templates');
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Invalid simulator ZIP');
    $budget = new RcStream();
    $hashes = [];
    try {
        foreach (rcZipMembers($zip) as $key => [$index, , $size, $dir]) {
            ensure(str_starts_with($zip->getNameIndex($index), $folder)
                && !preg_match('/\.(mobileprovision|p12|pem|key)$/iD', $key), 'Unexpected simulator archive entry');
            checkSourceName($key);
            if ($dir) {
                continue;
            }
            if (in_array(basename($key), ['Info.plist', 'surface-version.txt', 'installed.json'], true)) {
                ensure($size <= 4194304, 'Oversized app metadata');
            }
            $stream = $zip->getStreamIndex($index);
            $sha = hash_init('sha256');
            $crc = hash_init('crc32b');
            try {
                while ($size > 0) {
                    $part = $budget->read($stream, min($size, 65536));
                    hash_update($sha, $part);
                    hash_update($crc, $part);
                    $size -= strlen($part);
                }
                ensure(hexdec(hash_final($crc)) === $zip->statIndex($index)['crc'], 'Corrupt simulator archive');
                $hashes[$key] = hash_final($sha);
            } finally {
                fclose($stream);
            }
        }
        rcMobileResources($hashes, $folder, $resources);
        $info = rcIosInfo($zip->getFromName($folder . 'Info.plist'));
        ensure($info['CFBundleIdentifier'] === "dev.surfacephp.$name" && $info['CFBundleExecutable'] === 'surface'
            && $info['CFBundleSupportedPlatforms'] === ['iPhoneSimulator'] && $info['UIDeviceFamily'] === [1, 2]
            && isset($hashes[$folder . '_CodeSignature/CodeResources']), 'Different application or platform');
        $uuid = rcIosUuid($zip->getFromName($folder . 'surface', 1048576));
        ensure($hashes[$folder . RC_IOS_LAUNCHER] === hash_file('sha256', "$source/app.php")
            && $hashes[$folder . RC_IOS_CONNECTION] === hash_file('sha256', ROOT . '/src/PreviewConnection.php')
            && $hashes[$folder . RC_IOS_TRANSPORT] === hash_file('sha256', ROOT . '/src/PreviewTransport.php'),
            'Different launcher or preview transport');
        $result = ['uuid' => $uuid, 'archive' => $budget->digest($path), 'sdk' => $info['DTPlatformVersion']];
        $result['bytes'] = ['archive' => filesize($path), 'surface' => $zip->statName($folder . 'surface')['size'],
            'app' => array_sum(array_map(fn($key) => $zip->statName($key)['size'], array_keys($hashes)))];
        if ($go) {
            $project = $folder . RC_IOS_PROJECT;
            ensure($info['CFBundleVersion'] === (string) androidVersionCode($pins->go)
                && $info['CFBundleShortVersionString'] === explode('-', $pins->go)[0]
                && trim($zip->getFromName($project . 'vendor/surface-version.txt')) === $pins->go, 'Stale Go application');
            foreach (['Servers.php', 'composer.json', 'composer.lock'] as $file) {
                ensure($hashes[$project . $file] === hash_file('sha256', "$source/$file"), "Stale Go input: $file");
            }
            $result += rcIosPackages($zip, $project, $pins, $hashes);
        }
        return $result;
    } finally {
        $zip->close();
    }
}

function rcIosPng(string $path): string
{
    $header = file_get_contents($path, false, null, 0, 24);
    ensure(strlen($header) === 24 && substr($header, 0, 16) === "\x89PNG\r\n\x1a\n\0\0\0\rIHDR"
        && filesize($path) > 1000 && min(unpack('N2', $header, 16)) >= 320, 'Invalid simulator screenshot: ' . basename($path));
    return hash_file('sha256', $path);
}

function rcExactMap(object $actual, array $expected): bool
{
    $map = (array) $actual;
    ksort($map);
    ksort($expected);
    return $map === $expected;
}

function rcIosPlugins(object $probe, string $version): void
{
    $v = $probe->results;
    $build = androidVersionCode($version);
    ensure(rcExactMap($probe->operations, RC_IOS_OPS) && rcExactMap($probe->classes, rcIosClasses())
        && count((array) $v) === 12 && !array_diff_key(RC_IOS_OPS, (array) $v)
        && $probe->installed->{RC_IOS_PROBE} === hash_file('sha256', ROOT . '/tests/runtime/ios-go/plugins.php')
        && $probe->installed->{RC_IOS_LAUNCHER} === rcProbeLauncher() && $probe->build === $build
        && rcExactMap($v->force_update, ['installed' => $build, 'minimum' => 1, 'required' => false]),
        'Unexpected iOS operations or version');
    ensure(rcExactMap($v->device, ['platform' => 'ios', 'family' => 'unix', 'architecture' => 'aarch64'])
        && $v->ble === 'disconnected' && $v->background_tasks === [] && $v->shortcuts === []
        && $v->permissions->permission === 'camera' && is_bool($v->permissions->granted)
        && $v->permissions->shouldShowRationale === false, 'Unexpected simulator plugin result');
    $network = $v->network;
    ensure(is_bool($network->connected) && $network->validated === null && $network->internet === null
        && is_array($network->transports) && is_bool($network->expensive)
        && array_all(['camera', 'biometrics', 'nfc', 'text_to_speech', 'screenshots'], fn($key) => is_bool($v->$key)),
        'Invalid network, availability or state result');
}

function rcIosObservations(string $folder, object $report, array $original, object $pins): array
{
    $sources = ['PreviewTransport.php' => hash_file('sha256', ROOT . '/src/PreviewTransport.php')];
    $sources['PreviewConnection.php'] = hash_file('sha256', ROOT . '/src/PreviewConnection.php');
    foreach (['app.php', 'Servers.php'] as $key) {
        $sources[$key] = hash_file('sha256', ROOT . "/apps/surface-go/$key");
    }
    ensure($report->test === hash_file('sha256', ROOT . '/tests/ios-go.php')
        && $report->simulator === hash_file('sha256', ROOT . '/tests/simulator.php')
        && $report->launch === hash_file('sha256', ROOT . '/tests/ios-simulator.php')
        && $report->archive === $original['archive'] && $report->version === $pins->go && rcExactMap($report->original, $sources)
        && $report->status === 'PASS' && $report->level === 'emulator', 'Stale Go tests or application');
    rcIosPlugins($report->plugins, $pins->go);
    $pairs = $report->pairing;
    $component = $report->components;
    $components = rcComponents($component->report, 'ios', 1);
    ensure($component->device === $pairs->iPhone->device
        && $component->installed->{RC_IOS_LAUNCHER} === hash_file('sha256', ROOT . '/tests/runtime/desktop-components/app.php')
        && !property_exists($component->installed, RC_IOS_PROBE)
        && !in_array($component->pid, [$pairs->iPhone->pid, $report->plugins->pid], true)
        && $component->screen === rcIosPng("$folder/iPhone-components.png")
        && !in_array($component->screen, [$pairs->iPhone->screens->connected->sha256, $pairs->iPhone->screens->reload->sha256], true),
        'Wrong iOS component probe, screenshot or process');
    $components['screen'] = $component->screen;
    ensure(count((array) $pairs) === 2 && $pairs->iPhone->device !== $pairs->iPad->device
        && $report->plugins->pid !== $pairs->iPhone->pid, 'Missing simulator or new application process');
    foreach ([$report->plugins, $component, $pairs->iPhone, $pairs->iPad] as $item) {
        $installed = $item->installed;
        ensure(is_int($item->pid) && $item->pid > 0 && $installed->uuid === $original['uuid']
            && $installed->{RC_IOS_TRANSPORT} === $sources['PreviewTransport.php']
            && $installed->{RC_IOS_CONNECTION} === $sources['PreviewConnection.php']
            && preg_match('/^[0-9a-f]{64}$/D', $installed->surface) && preg_match('/^[0-9a-f]{64}$/D', $installed->{RC_IOS_LAUNCHER})
            && $installed->{RC_IOS_LAUNCHER} !== $sources['app.php'], 'Different installed Go binary, transport or test');
    }
    $launcher = $pairs->iPhone->installed->{RC_IOS_LAUNCHER};
    ensure($launcher === $pairs->iPad->installed->{RC_IOS_LAUNCHER} && $launcher !== $report->plugins->installed->{RC_IOS_LAUNCHER},
        'Unmatched instrumented launchers');
    $devices = readJson("$folder/simulators.json")->devices;
    foreach ($pairs as $model => $pair) {
        $choices = [];
        foreach ($devices as $key => $rows) {
            foreach ($rows as $device) {
                if ($device->isAvailable === true && str_starts_with($device->name, "$model ")) {
                    $choices[$key] = $device->udid;
                    break;
                }
            }
        }
        $runtime = iosRuntime(array_keys($choices), $original['sdk']);
        simulatorFixture($pair->device, 'dev.surfacephp.go');
        $screens = $pair->screens;
        ensure(!property_exists($pair->installed, RC_IOS_PROBE) && $choices[$runtime] === $pair->device
            && $pair->delayUs === ($model === 'iPad' ? 7_250_000 : 2_100_000)
            && $pair->unauthorized === 401 && count((array) $screens) === 2, 'Wrong simulator or missing pairing checks');
        $size = substr($screens->connected->text, strlen('Connected 1 '));
        ensure(in_array($size, $model === 'iPhone' ? ['compact'] : ['medium', 'expanded', 'large'], true), 'Unexpected breakpoint');
        foreach (['connected' => 'Connected 1 ', 'reload' => 'Reloaded 2 '] as $stage => $text) {
            ensure(rcExactMap($screens->$stage, ['text' => $text . $size, 'sha256' => rcIosPng("$folder/$model-$stage.png")]),
                'Missing preview or stateful reload evidence');
        }
        ensure($screens->connected->sha256 !== $screens->reload->sha256, 'Identical simulator screenshots');
    }
    return ['operations' => RC_IOS_OPS, 'classes' => rcIosClasses(), 'components' => $components,
        'pairing' => $pairs, 'level' => 'emulator/PHP API'];
}

// A delay in a fixture alone does not establish that the simulator lost a
// response. Check the worker's actual trace between the two iPad captures.
function rcIosRecovery(string $log, object $pair): array
{
    $before = 'iPad ' . $pair->screens->connected->text;
    $after = 'iPad ' . $pair->screens->reload->text;
    $stage = $replies = $pollMs = 0;
    foreach (explode("\n", $log) as $line) {
        if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d+Z (.+)$/D', rtrim($line, "\r"), $match)) {
            continue;
        }
        $text = $match[1];
        if ($text === $before) {
            ensure($stage === 0, 'Repeated iPad connection');
            $stage = 1;
        } elseif ($text === $after) {
            ensure($stage === 5, 'Missing iPad timeout recovery before reload');
            $stage = 6;
        } elseif ($stage >= 1 && $stage < 6 && str_starts_with($text, '[Surface Go] INFO: ')) {
            $trace = substr($text, strlen('[Surface Go] INFO: '));
            if ($stage === 1 && preg_match('/^tick response in (\d{1,3})\.(\d{3})s$/D', $trace, $m)) {
                $time = 1000 * (int) $m[1] + (int) $m[2];
                if ($time * 1000 >= $pair->delayUs) {
                    $pollMs = $time;
                    $stage = 2;
                }
            } elseif ($trace === 'Recovered preview poll with pending calls') {
                ensure(in_array($stage, [2, 4], true), 'Unexpected iPad recovery');
                ++$replies;
                $stage = 3;
            } elseif ($stage === 3 && preg_match('/^snapshot response in \d+\.\d{3}s$/D', $trace)) {
                $stage = 4;
            } elseif ($stage === 4 && preg_match('/^event response in \d+\.\d{3}s$/D', $trace)) {
                $stage = 5;
            }
        }
    }
    ensure($pair->delayUs === 7_250_000 && $stage === 6 && $replies > 0, 'No complete iPad timeout recovery');
    return compact('pollMs', 'replies');
}

function rcIosCheck(string $folder, array $resources = RC_MOBILE_RESOURCES): array
{
    $pins = readJson(__DIR__ . '/component-versions.json');
    $smoke = readJson("$folder/ios-result.json");
    $safeArea = $smoke->safeArea;
    unset($smoke->safeArea);
    ensure(rcExactMap($smoke, ['ok' => true, 'platform' => 'ios', 'classCount' => 1, 'animation' => true])
        && count((array) $safeArea) === 4 && isset($safeArea->top, $safeArea->left, $safeArea->right, $safeArea->bottom)
        && $safeArea->top > 0 && array_all((array) $safeArea, fn($x) => (is_int($x) || is_float($x)) && is_finite($x) && $x >= 0),
        'iOS smoke or safe area failed');
    $go = rcIosBundle("$folder/SurfaceGo.app.zip", $pins, true, $resources);
    $counter = rcIosBundle("$folder/SurfacePHP.app.zip", $pins, false, $resources);
    ensure($go['uuid'] !== $counter['uuid'] && $go['sdk'] === $counter['sdk'], 'Wrong simulator binaries');
    $report = hash_file('sha256', "$folder/ios-go.json");
    foreach (['ios.png', 'surface-go.png'] as $name) {
        $screenshots[$name] = rcIosPng("$folder/$name");
    }
    return compact('go', 'counter', 'report', 'smoke', 'safeArea', 'screenshots')
        + rcIosObservations($folder, readJson("$folder/ios-go.json"), $go, $pins);
}

if (realpath($argv[0]) === __FILE__) {
    $result = rcIosCheck($argv[1]);
    testReport("$argv[1]/ios-verified.json", $result);
    foreach (['counter', 'go'] as $name) {
        echo "iOS Simulator $name: ", json_encode($result[$name]['bytes'], JSON_THROW_ON_ERROR),
            ' bytes, archive SHA-256 ', $result[$name]['archive'], "\n";
    }
    echo "Verified iOS simulator smoke and Go: 33 packages, 12 operations, pairing and reload on iPhone and iPad\n";
}
