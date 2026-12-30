<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-ios.php';
require_once ROOT . '/tests/ios-probes.php';
require_once ROOT . '/tests/macos-probes.php';
require_once ROOT . '/tests/android-libraries.php';
require_once ROOT . '/tests/acceptance-profiles.php';
require_once ROOT . '/tests/jvm-fixtures.php';

function rcHash(string $value): bool
{
    return preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
}

function rcSourceHashes(string $path, bool $windows = false): array
{
    $raw = file_get_contents($path);
    $values = [hash('sha256', $raw)];
    if ($windows && !str_contains($raw, "\0")) {
        $values[] = hash('sha256', str_replace("\n", "\r\n", str_replace("\r\n", "\n", $raw)));
    }
    return array_unique($values);
}

function rcVerifyCheckout(string $snapshot, string $commit, array $names): array
{
    $names = array_unique($names);
    sort($names, SORT_STRING);
    ensure($names && preg_match('/^[a-f0-9]{40}$/D', $commit), 'Missing source identity');
    $raw = output(['git', '--no-replace-objects', '--literal-pathspecs', 'ls-tree', '-rz', $commit, '--', ...$names], $snapshot);
    $checked = [];
    $root = realpath(ROOT);
    foreach (explode("\0", rtrim($raw, "\0")) as $row) {
        ensure(str_contains($row, "\t"), 'Missing Git input');
        [$meta, $name] = explode("\t", $row, 2);
        [$mode, $kind, $blob] = explode(' ', $meta);
        $path = "$root/$name";
        ensure(in_array($name, $names, true) && in_array($mode, ['100644', '100755'], true)
            && $kind === 'blob' && is_file($path) && realpath($path) === $path, "Wrong source file: $name");
        $data = file_get_contents($path);
        ensure(sha1('blob ' . strlen($data) . "\0" . $data) === $blob, "Stale source: $name");
        $checked[$name] = hash('sha256', $data);
    }
    ksort($checked, SORT_STRING);
    ensure(array_keys($checked) === $names, 'Missing input in candidate Git tree');
    return $checked;
}

function rcAppleSources(object $report, string $target): array
{
    $plugins = $report->source->directory;
    ensure(str_starts_with($plugins, '/') && basename($plugins) === 'plugins' && rcPath(substr($plugins, 1)) === substr($plugins, 1),
        'Expected a checkout plugin directory');
    $host = dirname($plugins);
    $root = realpath(ROOT);
    $files = [];
    $match = function (object $hosted, array $current) use ($root, $host, &$files) {
        $wanted = [];
        foreach ($current as $path => $value) {
            ensure(str_starts_with($path, "$root/"), 'Unexpected local Apple input');
            $name = substr($path, strlen($root) + 1);
            $wanted["$host/$name"] = $files[$name] = $value;
        }
        ensure(rcExactMap($hosted, $wanted), 'Different Apple probe inputs');
    };
    if ($target === 'ios') {
        $current = [];
        iosInputs("$root/plugins", $current);
        $match($report->inputSha256, $current['inputSha256']);
        ensure($report->packages === IOS_PROBES, 'Incomplete iOS plugin set');
    } else {
        foreach (['macos-probes.php', 'macos-probes.m', 'apple-probe-sources.php'] as $file) {
            $inputs[$file] = $files["tests/$file"] = hash_file('sha256', "$root/tests/$file");
        }
        ensure(rcExactMap($report->inputs, $inputs) && count((array) $report->cases) === count(MAC_PROBES)
            && !array_diff(MAC_PROBES, array_keys((array) $report->cases)), 'Changed macOS probe or plugin set');
        foreach ($report->cases as $slug => $case) {
            $match($case->sources, macInputs("$root/plugins", $slug));
        }
    }
    return $files;
}

function rcSimulatorBuild(object $report, string $bundle): object
{
    $build = $report->build;
    $commands = $report->commands;
    $work = dirname($bundle);
    $xml = "$work/probe.plist";
    $der = "$work/probe.der";
    $binary = "$bundle/Probe";
    ensure(basename($bundle) === 'Probe.app' && str_starts_with($bundle, '/') && rcPath(substr($bundle, 1)) === substr($bundle, 1)
        && $build->architecture === 'arm64' && $build->platform === 'IOSSIMULATOR' && $build->executable === $report->executable
        && $build->xml === hash('sha256', probeKeychain()) && rcHash($build->der)
        && $build->info === hash('sha256', probePlist(probeMetadata($report->sdk))), 'Unexpected simulator binary or entitlement metadata');
    $compiles = array_values(array_filter($commands, fn($cmd) => array_slice($cmd, 0, 4) === ['xcrun', '--sdk', 'iphonesimulator', 'clang']));
    $suffix = [...probeEntitlements($xml, $der), '-o', $binary];
    ensure(count($compiles) === 1 && array_slice($compiles[0], 4, 2) === ['-target', 'arm64-apple-ios17.0-simulator']
        && array_slice($compiles[0], -count($suffix)) === $suffix, 'Unexpected simulator linker options');
    $required = [
        ['/usr/bin/derq', 'query', '-f', 'xml', '-i', $xml, '-o', $der, '--raw'], $compiles[0],
        ['codesign', '--force', '--sign', '-', $bundle], ['codesign', '--verify', '--strict', $bundle],
        ['xcrun', 'lipo', $binary, '-verify_arch', 'arm64'], ['xcrun', 'vtool', '-show-build', $binary],
    ];
    $filtered = array_filter($commands, fn($cmd) => in_array($cmd[0], ['codesign', '/usr/bin/derq'], true) || in_array($cmd, $required, true));
    $install = array_find_key($commands, fn($cmd) => array_slice($cmd, 0, 3) === ['xcrun', 'simctl', 'install']);
    ensure(array_values($filtered) === $required && $install !== null && array_key_last($filtered) < $install,
        'Simulator packaging or signature checks incomplete');
    return $build;
}

function rcSimulator(object $report): array
{
    $device = $report->created;
    $stages = ['grant', 'revoke', 'grant-again'];
    simulatorFixture($device, IOS_PROBE_ID);
    ensure($report->level === 'emulator' && rcExactMap($report->stages, array_fill_keys($stages, 'PASS'))
        && $report->deleted === $device && rcHash($report->executable) && str_starts_with($report->xcode, 'Xcode ')
        && str_contains($report->model, '.iPhone-'), 'Invalid simulator lifecycle or installed executable');
    $commands = $report->commands;
    $sdk = ['xcrun', '--sdk', 'iphonesimulator', '--show-sdk-version'];
    ensure(count($commands) === count($report->seconds) && array_all($report->seconds, fn($v) => (is_float($v) || is_int($v)) && $v >= 0)
        && count(array_keys($commands, $sdk, true)) === 1 && iosRuntime([$report->runtime], $report->sdk) === $report->runtime
        && count((array) $report->launches) === 3, 'Incomplete simulator log');
    $actions = [];
    foreach ($commands as $command) {
        if (array_slice($command, 0, 2) === ['xcrun', 'simctl']) {
            $actions[] = array_slice($command, 2);
        }
    }
    $bundle = $actions[3][2];
    $expected = [['list', 'runtimes', '-j'], ['create', $actions[1][1], $report->model, $report->runtime],
        ['bootstatus', $device, '-b'], ['install', $device, $bundle], ['get_app_container', $device, IOS_PROBE_ID, 'app']];
    foreach ($stages as $stage) {
        $attempts = $report->launches->$stage;
        ensure(is_array($attempts) && count($attempts) >= 1 && count($attempts) <= 5, 'Unexpected simulator launch count');
        $last = array_pop($attempts);
        ensure($last->exit === 0 && is_int($last->pid) && $last->pid > 0
            && array_all($attempts, fn($item) => rcExactMap($item, ['exit' => 1, 'denied' => true])), 'Unverified simulator launch or retry');
        $expected[] = ['privacy', $device, $stage === 'revoke' ? 'revoke' : 'grant', 'location', IOS_PROBE_ID];
        if ($stage !== 'revoke') {
            $expected[] = ['location', $device, 'set', '52.5200,13.4050'];
        }
        $expected[] = ['launch', $device, IOS_PROBE_ID, $stage];
        $expected[] = ['get_app_container', $device, IOS_PROBE_ID, 'data'];
        $expected[] = ['terminate', $device, IOS_PROBE_ID];
    }
    ensure($actions === [...$expected, ['shutdown', $device], ['delete', $device]], 'Wrong simulator, permission or location input');
    return ['level' => 'emulator/ABI', 'packages' => $report->packages, 'simulator' => $report->runtime,
        'build' => rcSimulatorBuild($report, $bundle), 'sdk' => $report->sdk, 'launches' => $report->launches,
        'model' => $report->model, 'compiler' => $report->xcode, 'stages' => $stages, 'binary' => $report->executable];
}

function rcApple(object $report, string $target, ?array $libraries = null): array
{
    ensure(in_array($target, ['ios', 'macos'], true) && $report->status === 'PASS'
        && str_starts_with($report->host, 'Darwin ') && str_ends_with($report->host, ' arm64'), 'Expected a passing native Apple report');
    $details = ['target' => $target, 'host' => $report->host, 'inputs' => rcAppleSources($report, $target)];
    if ($target === 'ios') {
        ensure($libraries === null, 'Unexpected iOS libraries');
        return $details + rcSimulator($report);
    }
    return $details + rcMacObservations($report, $libraries, $libraries === null);
}

function rcMacObservations(object $report, ?array $libraries, bool $keychain): array
{
    ensure($report->level === 'runtime/ABI' && str_starts_with($report->compiler, 'Apple clang version ')
        && rcHash($report->probeSha256), 'Unverified macOS probe');
    $totals = ['operations' => 0, 'handles' => 0, 'replies' => 0];
    $records = [];
    foreach ($report->cases as $slug => $case) {
        $stages = ['abi'];
        if ($slug === 'secure-storage' && $keychain) {
            array_push($stages, 'create', 'isolated', 'read', 'cleanup');
            ensure((bool) preg_match('/^dev\.surfacephp\.probe\.[a-f0-9]{32}\.surface\.secure-storage$/D', $case->testService),
                'Keychain service is not isolated');
        }
        ensure($case->status === 'PASS' && array_keys((array) $case->observations) === $stages
            && rcHash($case->librarySha256), "Missing macOS observation: $slug");
        $id = str_replace('-', '_', $slug);
        $lib = "libsurface_plugin_$id.dylib";
        ensure($libraries === null || $libraries["macos/arm64/$lib"] === $case->librarySha256, 'Wrong signed macOS library');
        $checks = array_values(array_filter($case->commands, fn($cmd) => array_slice($cmd, 0, 3) === ['codesign', '--verify', '--strict']));
        $invocations = array_slice($case->commands, -count($stages));
        ensure(count($checks) === 1 && count($checks[0]) === 4 && basename($checks[0][3]) === $lib
            && array_map(fn($cmd) => array_slice($cmd, 1), $invocations) === array_map(fn($stage) => [$checks[0][3], $id, $stage], $stages),
            "Unexpected macOS probe invocation: $slug");
        $counts = [];
        foreach ($case->observations as $stage => $line) {
            ensure(preg_match('/^PASS ([1-9]\d*) operations, ([1-9]\d*) handles, ([1-9]\d*) replies freed$/D', $line, $m) === 1,
                "Invalid ABI results: $slug");
            [, $operations, $handles, $replies] = array_map('intval', $m);
            ensure(2 <= $handles && $handles <= $operations && $operations < $replies, "Impossible ABI counters: $slug");
            $counts[$stage] = compact('operations', 'handles', 'replies');
            if ($stage === 'abi') {
                foreach ($counts[$stage] as $key => $value) {
                    $totals[$key] += $value;
                }
            }
        }
        $records[$slug] = ['library' => $case->librarySha256, 'counts' => $counts];
    }
    ksort($records);
    return ['compiler' => $report->compiler, 'level' => $report->level, 'packages' => array_keys($records),
        'cases' => $records, 'abi' => $totals, 'keychain' => $keychain];
}

function rcDesktopAbi(string $folder, string $system, array $assets, string $version): array
{
    $report = readJson("$folder/abi.json");
    $windows = $system === 'windows';
    ensure($report->sdk === $version && $report->status === 'PASS' && $report->level === 'runtime/ABI'
        && $report->system === $system && in_array($report->test, rcSourceHashes(ROOT . '/tests/desktop-probes.php', $windows), true)
        && in_array($report->abi, rcSourceHashes(ROOT . '/tests/package-abi.php', $windows), true), 'Wrong desktop test, SDK or host');
    $prefix = ['linux' => 'linux/', 'windows' => 'windows/x64/', 'macos' => 'macos/arm64/'][$system];
    $expected = [];
    foreach (readJson(__DIR__ . '/component-versions.json')->plugins as $slug => $pin) {
        $file = ROOT . '/' . publicPluginPath($slug) . '/composer.json';
        $meta = readJson($file)->extra->surfacephp ?? null;
        if (!isset($meta->plugin) || !in_array($system, $meta->desktopPlatforms ?? [$system], true)) {
            continue;
        }
        $case = $report->cases->$slug;
        $name = ($windows ? '' : 'lib') . 'surface_plugin_' . str_replace('-', '_', $slug)
            . ($windows ? '.dll' : ($system === 'linux' ? '.so' : '.dylib'));
        ensure($case->file === $name && in_array($case->manifest, rcSourceHashes($file, $windows), true)
            && $case->status === 'PASS' && rcHash($case->sha256), "Different plugin or failed ABI: $slug");
        $expected[$prefix . $name] = $case->sha256;
    }
    $actual = array_filter($assets, fn($key) => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
    ensure(count($expected) === 23 && count((array) $report->cases) === 23
        && rcExactMap((object) $actual, $expected), 'Incomplete desktop library set');
    $packages = array_keys((array) $report->cases);
    sort($packages);
    $result = ['host' => $report->host, 'level' => $report->level, 'packages' => $packages];
    if ($system === 'macos') {
        $path = "$folder/abi.objc.json";
        ensure(hash_file('sha256', $path) === $report->objc, 'Changed Objective-C evidence');
        $result['objc'] = rcApple(readJson($path), $system, $assets);
    }
    return $result;
}

function rcWindowsRuntime(object $report, string $sdk, array $assets): array
{
    $zip = apkFile($sdk);
    $runners = array_map(fn($name) => hash('sha256', $zip->getFromName($name)), ['surface-core.exe', 'surface-app.exe']);
    $zip->close();
    return rcWindowsLaunches($report, hash_file('sha256', $sdk), $assets, $runners);
}

function rcWindowsLaunches(object $report, string $digest, array $assets, array $runners): array
{
    $expected = ['counter' => 'Count: 2', 'extensions' => 'SQLite result: 42', 'device' => 'Device: windows',
        'create' => 'Storage result: Created', 'isolated' => 'Storage result: Isolated',
        'restart-and-remove' => 'Storage result: Removed', 'absent' => 'Storage result: Isolated'];
    ensure(count($runners) === 2 && array_all($runners, rcHash(...)) && rcHash($digest)
        && $report->level === 'runtime' && $report->status === 'PASS' && strtolower($report->sdk) === $digest
        && strtolower($report->storage) === $assets['windows/x64/surface_plugin_secure_storage.dll']
        && in_array(strtolower($report->script), rcSourceHashes(ROOT . '/tests/windows-kit.ps1', true), true)
        && in_array(strtolower($report->fixture), rcSourceHashes(ROOT . '/tests/runtime/secure-storage/app.php', true), true)
        && array_column($report->cases, 'case') === array_keys($expected), 'Wrong Windows runtime inputs or cases');
    foreach ($report->cases as $case) {
        ensure($case->status === 'PASS' && $case->expected === $expected[$case->case]
            && in_array(strtolower($case->executable), $runners, true) && rcHash(strtolower($case->log)), "Unexpected result: $case->case");
    }
    return ['host' => $report->host, 'level' => $report->level, 'cases' => array_keys($expected), 'sdk' => strtolower($report->sdk)];
}

function rcCheckedCommands(object $row): array
{
    ensure($row->status === 'PASS' && is_array($row->commands) && $row->commands !== [], 'Missing successful commands');
    foreach ($row->commands as $cmd) {
        ensure($cmd->argv && is_int($cmd->exit) && empty($cmd->interrupted)
            && (isset($cmd->expectedError) ? $cmd->exit > 0 : $cmd->exit === 0)
            && rcHash($cmd->stdoutSha256), 'Failed, interrupted or missing command');
    }
    return array_values(array_filter($row->commands, fn($cmd) => isset($cmd->log)));
}

function rcPackageInventory(string $catalog, array $packages, array $names): array
{
    $entries = [];
    $count = 0;
    foreach ($names as $name) {
        $item = $packages[$name];
        $path = "$catalog/packages/$name-$item->version.zip";
        ensure(preg_match('/^[a-z][a-z0-9-]*$/D', $name) && dirname($path) === "$catalog/packages"
            && !is_link($path) && hash_file('sha256', $path) === $item->sha256, "Wrong package archive: $name");
        $zip = apkFile($path);
        $count += count(apkEntries($zip));
        $manifest = json_decode($zip->getFromName('composer.json'), flags: JSON_THROW_ON_ERROR);
        $zip->close();
        ensure($manifest->name === "surfacephp/$name" && $manifest->version === $item->version, "Wrong Composer package: $name");
        if ($name === 'dev-client') {
            ensure(!isset($manifest->extra->surfacephp), 'Unexpected Dev Client plugin registration');
            $entries[$name] = new stdClass();
        } else {
            $entries[$name] = $manifest->extra->surfacephp ?? new stdClass();
        }
    }
    return [$entries, $count];
}

function rcInstallation(object $install, array $entries, int $count): void
{
    $packages = array_keys($entries);
    sort($packages);
    $features = array_unique(array_merge(...array_values(array_map(fn($entry) => $entry->features ?? [], $entries))));
    sort($features);
    ensure($install->packages === $packages && $install->features === $features
        && $install->fixtureSha256 === hash_file('sha256', ROOT . '/tests/runtime/package/app.php')
        && $install->verifiedFiles === $count, 'Incomplete Composer installation');
}

function rcProfileProject(object $report, object $row, string $name, array $packages, bool $features = true): string
{
    $cli = $report->tests->install->commands[1]->argv[0];
    $sdk = dirname($cli);
    $work = dirname($sdk);
    $project = "$work/$name";
    $expected = [[[$cli, 'new', $project], $work], [[$cli, 'plugin', 'add', ...$packages], $project]];
    if ($features) {
        $expected[] = [["$sdk/php.bin", '-n', "$sdk/plugins.php", 'features', $project], $work];
    }
    $actual = [];
    foreach ($row->commands as $i => $command) {
        if (!isset($command->log)) {
            $actual[$i] = [$command->argv, $command->cwd];
        }
    }
    ensure($expected === $actual, "Wrong profile project: $name");
    return $project;
}

function rcInputHashes(object $row, string $suffix): array
{
    return array_values(array_filter((array) $row->inputs, fn($name) => str_ends_with($name, $suffix), ARRAY_FILTER_USE_KEY));
}

function rcGoLaunch(object $row, array $packages, string $sdk, string $catalog): array
{
    $source = ROOT . '/apps/surface-go';
    foreach (['app.php', 'Servers.php', 'tests/launcher.php'] as $key) {
        $expected[$key] = hash_file('sha256', "$source/$key");
    }
    ensure(rcExactMap($row->goSources, $expected) && rcInputHashes($row, '/Go/tests/launcher.php') === [$expected['tests/launcher.php']],
        'Stale Go launcher sources');
    $manifest = readJson("$source/composer.json");
    $versions = [];
    foreach (stockGoPackages($packages) as $name => $entry) {
        $versions[$name] = $entry->version;
    }
    $required = [];
    foreach ($manifest->require as $name => $pin) {
        if (str_starts_with($name, 'surfacephp/')) {
            $required[basename($name)] = $pin;
        }
    }
    ensure(count($versions) === 33 && rcExactMap((object) $required, $versions)
        && $manifest->provide->{'surfacephp/surface'} === $sdk, 'Different Go catalog or SDK');
    rcInstallation($row->installation, ...rcPackageInventory($catalog, $packages, array_keys($versions)));
    return $versions;
}

function rcProfileCatalog(object $report, string $catalog): array
{
    $packages = [];
    $path = "$catalog/catalog.json";
    ensure(hash_file('sha256', $path) === $report->catalogs[0]->sha256, 'Different profile catalog');
    foreach (readJson($path)->packages as $name => $entry) {
        ensure(preg_match('~^surfacephp/[a-z][a-z0-9-]*$~D', $name) === 1, "Invalid package: $name");
        $packages[basename($name)] = $entry;
    }
    ksort($packages);
    return $packages;
}

function rcProfileLog(string $logs, object $command): string
{
    $file = "$logs/" . rcPath($command->log);
    ensure(!is_link($file) && is_file($file), 'Missing profile log');
    $text = file_get_contents($file);
    ensure(hash('sha256', $text) === $command->stdoutSha256, 'Different profile output');
    return $text;
}

function rcPhpBinary(string $file): bool
{
    return preg_match('~^(?:/[^/\r\n]+)*/?php(?:[0-9]+(?:\.[0-9]+)?)?$~D', $file) === 1
        && !str_contains($file, '/../');
}

function rcPairing(object $report, string $catalog, string $sdk, ?string $logs = null): array
{
    $rows = $report->tests;
    $packages = rcProfileCatalog($report, $catalog);
    ensure(count($packages) === 85 && hash_file('sha256', $sdk) === $report->sdkSha256, 'Different pairing SDK or catalog');
    $client = $packages['dev-client'];
    $path = "$catalog/packages/dev-client-$client->version.zip";
    ensure(hash_file('sha256', $path) === $client->sha256, 'Different Dev Client archive');
    $custom = hash('sha256', apkFile($path)->getFromName('src/DevClient.php'));
    $zip = apkFile($sdk);
    $autoload = hash('sha256', $zip->getFromName('sdk/autoload.php'));
    ensure(trim($zip->getFromName('sdk-version')) === $report->version
        && hash('sha256', $zip->getFromName('surface')) === $rows->install->cliSha256
        && hash('sha256', $zip->getFromName('sdk/src/DevClient.php')) === hash_file('sha256', ROOT . '/src/DevClient.php'),
        'Different embedded launcher');
    $zip->close();
    $markers = [
        'preview-protocol' => ['preview-protocol' => 'Preview protocol, authentication and reload passed'],
        'go-launcher' => ['go-launcher' => 'Launcher checks passed'],
    ];
    $suffix = '/vendor/surfacephp/dev-client/src/DevClient.php';
    foreach (['builtin', 'standalone'] as $name) {
        $row = $rows->{"profile/preview-$name"};
        $separate = $name === 'standalone';
        ensure(($separate ? $row->launcher == $client : !isset($row->launcher))
            && rcInputHashes($row, '/sdk/autoload.php') === [$autoload]
            && rcInputHashes($row, $suffix) === ($separate ? [$custom] : []), "Different installed launcher input: $name");
        $markers["preview-$name"] = ["$name-codes" => '18/18 launcher checks passed',
            "$name-connection" => 'Dev Client pairing, native permissions, request dispatch, hot reload and Home passed'];
    }
    $install = dirname($rows->install->commands[1]->argv[0]);
    $verified = [];
    foreach ($markers as $name => $files) {
        $row = $rows->{"profile/$name"};
        $commands = rcCheckedCommands($row);
        ensure($row->level === ($name === 'preview-protocol' ? 'runtime' : 'runtime/mock'), 'Wrong pairing observation level');
        $required = ['loopback-only.sh'];
        if ($name === 'go-launcher') {
            $project = rcProfileProject($report, $row, 'Go', array_keys(stockGoPackages($packages)));
            $expected = [["$project/tests/launcher.php"]];
        } elseif ($name === 'preview-protocol') {
            $required[] = 'preview-protocol.php';
            $expected = [['preview-protocol.php', "$install/surface"]];
        } else {
            array_push($required, 'dev-client.php', 'launcher-pairing.php');
            $extra = $name === 'preview-standalone' ? [rcProfileProject($report, $row, 'Launcher', ['dev-client'], false) . $suffix] : [];
            $expected = [['launcher-pairing.php', "$install/sdk/autoload.php", ...$extra], ['dev-client.php', $install, ...$extra]];
        }
        foreach ($required as $script) {
            ensure(rcInputHashes($row, "/tests/$script") === [hash_file('sha256', ROOT . "/tests/$script")], "Stale pairing input: $script");
        }
        if (in_array($name, ['preview-builtin', 'preview-protocol'], true)) {
            ensure($commands === $row->commands, 'Unexpected pairing preparation');
        }
        ensure(array_column($commands, 'log') === array_map(fn($key) => "profiles/$key.log", array_keys($files)), 'Incomplete pairing log list');
        foreach ($commands as $i => $cmd) {
            $tools = "$cmd->cwd/tests";
            $args = $expected[$i];
            $script = array_shift($args);
            $script = str_starts_with($script, '/') ? $script : "$tools/$script";
            ensure(rcPhpBinary($cmd->argv[2]) && $cmd->argv === ['bash', "$tools/loopback-only.sh", $cmd->argv[2], $script, ...$args],
                "Wrong launcher script or installation: $name");
            if ($logs !== null) {
                $lines = array_count_values(explode("\n", rcProfileLog($logs, $cmd)));
                ensure(($lines[array_values($files)[$i]] ?? 0) === 1, 'Missing launcher result');
                if (str_ends_with($cmd->log, '-connection.log')) {
                    $recovery = 'Plugin result recovered before delivery, after acknowledgement loss and after worker restart';
                    ensure(($lines[$recovery] ?? 0) === 1, 'Missing recovery result');
                }
            }
            $verified[$cmd->log] = $cmd->stdoutSha256;
        }
    }
    return ['go' => rcGoLaunch($rows->{'profile/go-launcher'}, $packages, $report->version, $catalog),
        'launcher' => $client->sha256, 'logs' => $verified];
}

function rcJvm(object $report, string $catalog, ?string $logs = null): array
{
    $pins = rcProfileCatalog($report, $catalog);
    $checked = [];
    foreach (['jvm-plugins' => JVM_PLUGINS, 'jvm-admob' => ['admob']] as $name => $packages) {
        $row = $report->tests->{"profile/$name"};
        $commands = rcCheckedCommands($row);
        $plugin = $name === 'jvm-plugins';
        $stem = $plugin ? 'android' : 'admob';
        $script = "$stem-callbacks.php";
        $test = ROOT . '/tests/' . ($plugin ? 'AndroidCallbacks.java' : 'AdMobCallbacks.java');
        rcInstallation($row->installation, ...rcPackageInventory($catalog, $pins, $packages));
        ensure($row->level === 'unit/mock' && $row->packages === $packages && $row->installation->packages === $packages
            && count($commands) === 1 && $commands[0]->log === "profiles/$name.log", "Missing or mismatched JVM test: $name");
        $project = rcProfileProject($report, $row, $name, $packages);
        $command = $commands[0];
        $tools = "$command->cwd/tests";
        $argv = $command->argv;
        ensure(count($argv) === ($plugin ? 11 : 6) && array_slice($argv, 0, 2) === ['bash', "$tools/loopback-only.sh"]
            && rcPhpBinary($argv[2]) && $argv[3] === "$tools/$script"
            && array_slice($argv, -2) === ['--source', "$project/vendor/surfacephp"]
            && rcExactMap($row->inputs, [$argv[1] => hash_file('sha256', ROOT . '/tests/loopback-only.sh'),
                $argv[3] => hash_file('sha256', ROOT . "/tests/$script")]), "Wrong JVM runner or installed source: $name");
        if ($plugin) {
            $sdk = dirname($report->tests->install->commands[1]->argv[0]);
            ensure(str_starts_with($argv[4], '/') && $argv[5] === '--sdk' && str_starts_with($argv[6], '/')
                && array_slice($argv, 7, 2) === ['--zxing', "$sdk/android/zxing-core-3.5.3.jar"]
                && $row->androidJsonSha256 === ANDROID_JSON_PIN && $row->zxingSha256 === ZXING_PIN
                && is_int($row->calls) && $row->calls > 0 && $row->calls === $row->completions
                && $row->scenarios === preg_match_all('/^\s*scenario\("([^"]+)"/m', file_get_contents($test)),
                'Wrong JVM dependencies or incomplete callbacks');
        } else {
            ensure($row->calls === 34 && $row->completions === 34, 'Wrong AdMob callback count');
        }
        if ($logs !== null) {
            $text = rcProfileLog($logs, $command);
            $lines = array_count_values(explode("\n", $text));
            $sources = [ROOT . "/tests/$script", $test, ROOT . '/tests/jvm-fixtures.php', ROOT . "/tests/$stem.java.txt",
                ROOT . '/platform/android/SurfacePlugin.java'];
            foreach ($packages as $slug) {
                $files = preg_grep('/\.java$/D', iterator_to_array(filesIn(ROOT . "/plugins/$slug/android")));
                ensure($files !== [], "Missing Java sources: $slug");
                array_push($sources, ...array_values($files));
            }
            foreach ($sources as $path) {
                $line = basename($path) . ' ' . hash_file('sha256', $path);
                ensure(($lines[$line] ?? 0) > 0, 'Stale installed JVM test input');
                --$lines[$line];
            }
            if ($plugin) {
                $counts = jvmCounts($text, file_get_contents($test));
                ensure($counts === ['calls' => $row->calls, 'completions' => $row->completions, 'scenarios' => $row->scenarios]
                    && str_contains($text, ANDROID_JSON_PIN) && str_contains($text, ZXING_PIN), 'JVM results do not match the log');
            } else {
                ensure(str_contains($text, '34 AdMob operations, exactly one completion each, no pending deadlines'), 'Missing AdMob result');
            }
        }
        $checked[$name] = ['packages' => $packages, 'calls' => $row->calls, 'log' => $command->stdoutSha256];
    }
    return $checked;
}

function rcCli(object $report, ?string $logs = null): array
{
    $patterns = [
        'cli' => ['cli.sh', 'CLI smoke tests passed'],
        'cli-packages' => ['local-plugins.php', 'Offline catalog, Composer versions, edit protection, state migration, removal and recovery passed'],
        'cli-versions' => ['local-version-guard.php', null],
        'cli-runtime' => ['linux-runtime.php', 'Verified ELF dependencies, stripping, packed relocations and Web marker'],
    ];
    $guards = ['sdk: sync', 'sdk: remove clipboard', 'sdk: add files', 'sdk: update', 'sdk: update --dry-run',
        'package: add device', 'package: add surfacephp/device', 'lock: sync', 'lock: add device', 'lock: remove clipboard'];
    $checked = [];
    foreach ($patterns as $name => [$script, $marker]) {
        $row = $report->tests->{"profile/$name"};
        rcCheckedCommands($row);
        $command = $row->commands[0];
        $argv = $command->argv;
        ensure(count($row->commands) === 1 && $row->level === 'runtime' && $command->log === "profiles/$name.log"
            && count($argv) === 5 && $argv[0] === 'bash' && $argv[1] === "$command->cwd/tests/loopback-only.sh"
            && ($name === 'cli' ? $argv[2] === 'bash' : rcPhpBinary($argv[2])) && $argv[3] === "$command->cwd/tests/$script"
            && $argv[4] === $report->tests->install->commands[1]->argv[0]
            && rcExactMap($row->inputs, [$argv[1] => hash_file('sha256', ROOT . '/tests/loopback-only.sh'),
                $argv[3] => hash_file('sha256', ROOT . "/tests/$script")]), "Different CLI script or installation: $name");
        if ($logs !== null) {
            $lines = explode("\n", rtrim(rcProfileLog($logs, $command), "\n"));
            if ($marker !== null) {
                ensure(count(array_filter($lines, fn($line) => str_starts_with($line, $marker))) === 1, "Missing CLI result: $name");
            } else {
                $results = array_values(preg_grep('/^(PASS|FAIL) /', $lines));
                ensure(array_slice($lines, -count($guards)) === $results && $results === array_map(fn($key) => "PASS $key", $guards),
                    'Missing or conflicting downgrade rejection');
            }
        }
        $checked[$name] = $command->stdoutSha256;
    }
    return $checked;
}
