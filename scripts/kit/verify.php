<?php

declare(strict_types=1);

require_once __DIR__ . '/../verify-build.php';
require_once __DIR__ . '/prepare.php';
require_once __DIR__ . '/collect.php';

// Verification runs in another workflow, after all three machines have exited.
// Read their reports as data; do not execute anything from the uploaded ZIPs.
function kitLine(string $log, string $text): void
{
    ensure(preg_match_all('/^\S+Z ' . preg_quote($text, '/') . '$/m', $log) === 1, "Missing or repeated observation: $text");
}

function kitJson(string $file): object
{
    $bytes = file_get_contents($file);
    // Windows PowerShell 5.1 writes a UTF-8 BOM.
    return json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $bytes), flags: JSON_THROW_ON_ERROR);
}

function confirmManifest(string $dir, string $platform, object $files, string $log): void
{
    $manifest = readJson("$dir/manifest.json");
    $inventory = (array) $files;
    $pin = $inventory['manifest.json'];
    unset($inventory['manifest.json']);
    ensure($manifest->platform === $platform && array_keys($inventory) === rehearsalFiles($platform)
        && rcExactMap($manifest->files, $inventory) && $pin === hash_file('sha256', "$dir/manifest.json")
        && array_all($inventory, fn($digest) => is_string($digest) && rcHash($digest)), 'Unexpected rehearsal inventory');
    $remaining = KIT_OBSERVATION_LIMIT;
    foreach ($inventory as $name => $_) {
        $size = filesize("$dir/$name");
        ensure($size > 0 && ($remaining -= $size) >= 0, 'Invalid rehearsal size');
    }
    kitLine($log, "Rehearsal manifest $platform: $pin");
}

function confirmKitInput(HostedBuild $build, string $platform, object $origin, string $dir, string $log): object
{
    $file = "$dir/verified/$platform.json";
    ensure(hash_file('sha256', $file) === $origin->report, 'Wrong observer report');
    $report = readJson($file);
    $base = rehearsalReport($report, $build, $platform);
    $input = readJson("$dir/input.json");
    $result = $report->result;
    ensure($input->platform === $platform && is_object($input->origin)
        && testReportJson((array) $input->origin) === testReportJson((array) $origin)
        && rcExactMap($input->source, (array) $build->source)
        && $input->version === ($build->source->sdk ?? $build->source->version)
        && $input->sdk === $result->sdk && $input->catalog === $result->catalog
        && rcExactMap($input->archive, (array) $result->archive), 'Rehearsed a different kit');
    $archive = $result->archive;
    kitLine($log, "Verified clean kit $base: $archive->files files, SHA-256 $archive->sha256");
    return $result;
}

function confirmLinks(string $platform, string $archive, object $report, string $log): array
{
    $linux = $platform === 'linux-x64';
    $fixture = $linux ? 'xdg-app.php' : 'browser-app.php';
    ensure(in_array($report->fixture, rcSourceHashes(__DIR__ . "/$fixture", $platform === 'windows-x64'), true),
        'Different browser or GTK project');
    $meta = ['id' => $linux ? 'dev.surfacephp.test.links' : 'dev.surfacephp.test.browser',
        'name' => $linux ? 'Links' : 'Browser', 'version' => '1.2.3', 'build' => 42, 'development' => true];
    if ($linux) {
        $uris = ['http://127.0.0.1:18765/check?source=kit', 'mailto:demo@example.invalid?subject=Demo&body=A%20%26%20B',
            'sms:+12025550123', 'tel:+12025550123'];
        $rows = $report->observations;
        ensure(is_array($rows) && array_keys($rows) === [0, 1] && $rows[0] == $rows[1], 'Expected matching GTK runs');
        foreach ($rows as $index => $row) {
            ensure(rcExactMap($row->info->value, $meta) && $row->info->name === 'Links' && $row->info->label === '1.2.3 (42)'
                && $row->info->error === null && preg_match('~^/data/[a-zA-Z0-9][a-zA-Z0-9._-]*$~D', $row->directory)
                && $row->received === $uris, 'Different GTK deliveries, metadata or profile');
            kitLine($log, 'PASS ' . ($index + 1) . ': four GTK deliveries, directory, metadata present');
        }
    } else {
        ensure($report->os === $platform && $report->archive === $archive && rcHash($report->binary)
            && is_array($report->results) && array_keys($report->results) === [0, 1], 'Wrong desktop export');
        foreach ($report->results as $index => $row) {
            $pass = $index + 1;
            ensure($row->pass === $pass && is_object($row->metadata) && rcExactMap($row->metadata, $meta)
                && $row->directory === 'isolated' && $row->storage === ($index ? 'restored and removed' : 'created')
                && $row->accepted === true && $row->received === true, 'Incomplete browser or storage proof');
            kitLine($log, "Launch $pass: callbacks=[\"directory\",\"info\",\"web\"] HTTP=1 running=0");
        }
        kitLine($log, "PASS $platform: two standalone launches, data directory persistence and two observed browser requests");
    }
    return ['metadata' => $meta, 'launches' => 2, 'deliveries' => $linux ? 8 : 2, 'storage' => 'created, restored and removed'];
}

function confirmInstaller(object $report, string $format, string $log): void
{
    $windows = $format === 'msix';
    ensure(in_array($format, ['pkg', 'msix'], true) && $report->format === $format && $report->cleanup === true
        && count($report->builds) === 2 && array_column($report->builds, 'version') === ['1.2.3', '1.2.4']
        && count(array_unique(array_map('strtolower', array_column($report->builds, 'sha256')))) === 2, 'Missing upgrade or cleanup');
    if ($windows) {
        ensure(preg_match('/^dev\.probe\.[0-9a-f]{32}$/D', $report->id)
            && $report->signing === 'temporary' && $report->downgrade === 'rejected', 'Wrong MSIX identity or downgrade');
        preg_match_all('/Z Activated ' . preg_quote($report->id, '/') . '_([a-z0-9]+)!App PID ([1-9]\d*)$/m', $log, $matches);
        ensure(count($matches[0]) === 2 && count(array_unique($matches[1])) === 1
            && count(array_unique($matches[2])) === 2, 'Wrong MSIX activation');
        kitLine($log, 'PASS MSIX: install, upgrade, runtime, downgrade rejection and removal');
    } else {
        ensure(preg_match('/^dev\.surfacephp\.probe\.[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $report->id)
            && $report->signing === 'ad hoc app, unsigned installer', 'Wrong PKG identifier or signing mode');
        kitLine($log, 'PASS macOS Installer: install, upgrade, runtime and cleanup');
    }
    $previous = -1;
    foreach ($report->builds as $index => $build) {
        ensure($build->count === 2 && rcHash(strtolower($build->sha256)), 'Missing installed runtime result');
        if ($windows) {
            ensure($build->installed === "{$report->id}_{$build->version}.0_x64__{$matches[1][0]}"
                && $build->pid === (int) $matches[2][$index], 'Wrong registered package or activation PID');
            $activation = strpos($log, $matches[0][$index]);
            ensure($activation > $previous, 'Wrong MSIX activation order');
            $previous = $activation;
            $line = "PASS installed MSIX $build->version.0, Count: 2, SHA-256 $build->sha256";
        } else {
            ensure($build->receipt === true, 'Missing PKG receipt');
            $line = "PASS installed PKG $build->version.42: Count: 2, SHA-256 $build->sha256";
        }
        kitLine($log, $line);
        $position = strpos($log, "Z $line\n");
        ensure($position > $previous, 'Unexpected installation order');
        $previous = $position;
    }
}

function confirmFormats(string $dir, string $runtime, string $log): array
{
    ensure(substr_count($log, 'Z [GNUPG:] VALIDSIG ') === 5 && substr_count($log, 'Z [GNUPG:] BADSIG ') === 5,
        'Missing GPG signature checks');
    $formats = $keys = [];
    foreach (KIT_FORMATS as $format) {
        $path = "$dir/formats/$format.json";
        $row = readJson($path);
        ensure($row->format === $format && rcHash($row->sha256) && $row->runtime === $runtime && rcHash($runtime)
            && preg_match('/^(?:[0-9A-F]{40}|[0-9A-F]{64})$/D', $row->signer)
            && $row->extract === 'PASS' && $row->signature === 'PASS' && $row->tamper === 'PASS'
            && $row->sandbox === ($format === 'flatpak' ? 'PASS' : 'N/A'), "Wrong $format result");
        $short = substr($row->signer, -16);
        ensure(substr_count($log, "Z [GNUPG:] VALIDSIG $row->signer ") === 1
            && substr_count($log, "Z [GNUPG:] BADSIG $short ") === 1, "Missing signature or tamper check: $format");
        $keys[] = $row->signer;
        kitLine($log, hash_file('sha256', $path) . "  ./$format.json");
        kitLine($log, "PASS $format extracted runtime: Count: 2");
        $formats[$format] = $row->sha256;
    }
    kitLine($log, 'PASS Flatpak sandbox: Count: 2');
    ensure(count(array_unique($formats)) === 5 && count(array_unique($keys)) === 5, 'Reused package or signing key');
    return $formats;
}

function confirmLinuxProjects(object $report, object $kit, bool $retained): void
{
    $p = readJson(ROOT . '/scripts/component-versions.json');
    $names = $retained ? ['clipboard', 'files'] : ['device'];
    $projects = ['empty' => []];
    foreach ($names as $name) {
        $projects[$name] = [$name];
        $version = $p->plugins->$name;
        $selection = $report->selection->$name;
        ensure($selection->version === $version && $selection->sha256 === $kit->files->{"catalog/packages/$name-$version.zip"}
            && rcExactMap($selection->native, []) && is_int($kit->exampleFiles->$name) && $kit->exampleFiles->$name > 0,
            "Different installed package: $name");
    }
    if ($retained) $projects['combined'] = $names;
    $test = $report->tests;
    $cli = $test->install->commands[1]->argv[0];
    $sdk = dirname($cli);
    $dir = $test->install->commands[0]->argv[3];
    ensure($report->schema === 1 && str_starts_with($report->host, 'Linux ') && $report->targets === ['linux']
        && $report->sdkSha256 === $kit->sdk && $report->version === $p->sdk && str_starts_with($report->php, 'PHP 8.5.12 ')
        && $report->fixturesSha256 === null && $report->assetHashes == new stdClass()
        && $report->androidRuntime == new stdClass() && count($report->catalogs) === 1
        && rcExactMap($report->catalogs[0], ['entries' => 85, 'sha256' => $kit->catalog,
            'versionsSha256' => $kit->files->{'versions.json'}, 'studioVersion' => $p->studio,
            'studioBase' => trim(file_get_contents(ROOT . '/scripts/studio-revision'))])
        && array_keys((array) $report->selection) === $names && rcExactMap($report->projects, $projects)
        && $kit->exampleFiles->device === $kit->deviceFiles
        && $dir === '/home/runner/work/_temp/rehearsal/clean/' . basename($kit->archive->name, '.zip')
        && preg_match('~^/tmp/surface-acceptance-[0-9a-f]{24}/Установка SDK$~D', $sdk)
        && array_all($test->install->commands, fn($call) => $call->cwd === dirname($sdk))
        && basename($cli) === 'surface' && $test->install->plugins === 84 && $test->install->selected === count($names)
        && $test->install->cliSha256 === $kit->executables->surface
        && array_column($test->install->commands, 'argv') === [['sh', "$dir/install.sh", '--from', $dir], [$cli, '--version'],
            [$cli, '--help'], ["$sdk/php.bin", '-n', '-v'], [$cli, 'plugin', 'list']], 'Different Linux kit installation');
    if ($retained) {
        ensure($report->command === ['checks/acceptance.php', $dir, '--report', dirname($dir, 2) . '/Selected packages',
            '--platform', 'linux', '--package', 'files', '--package', 'clipboard'], 'Different retained report command');
    }
    foreach (['runner' => 'acceptance.php', 'processRunner' => 'acceptance-process.php', 'androidBuild' => 'android-libraries.php',
        'packageAbi' => 'package-abi.php', 'packageFixture' => 'runtime/package/app.php'] as $key => $name) {
        ensure($report->{$key . 'Sha256'} === $kit->files->{"checks/$name"}, "Wrong shipped check: $name");
    }
    $cases = ['install'];
    $paths = [];
    foreach ($projects as $group => $selected) {
        array_push($cases, "composer/$group", "linux/$group");
        if ($selected) $cases[] = "remove/$group";
        $project = $test->{"composer/$group"}->commands[0]->argv[2];
        ensure(!isset($paths[$project]), 'Reused a kit project');
        $paths[$project] = true;
        $entries = $libs = [];
        $count = 0;
        foreach ($selected as $slug) {
            $library = "linux/libsurface_plugin_$slug.so";
            $libs[$library] = $kit->assets->$library;
            $entries[$slug] = readJson(ROOT . "/plugins/$slug/composer.json")->extra->surfacephp;
            $count += $kit->exampleFiles->$slug;
        }
        rcInstallation($test->{"composer/$group"}, $entries, $count);
        ensure(rcExactMap($test->{"linux/$group"}->libraries, $libs), 'Unexpected Linux kit libraries');
        rcProjectCommandSet($test, $group, $selected, $libs, false, $dir);
    }
    rcVerifyResults($report, $cases);
    ensure(array_all((array) $test, fn($row) => $row->level === 'runtime'), 'Wrong Linux kit evidence level');
}

function confirmStudio(string $dir, object $kit, string $log): object
{
    $studio = readJson("$dir/studio/observations.json");
    $binary = $kit->executables->{'surface-core.bin'};
    ensure(rcHash($binary) && rcHash($studio->deb) && $studio->package === 'dev.surfacephp.app' && $studio->version === '1.0.0'
        && $studio->test === hash_file('sha256', ROOT . '/tests/studio-browser.php')
        && $studio->driver === hash_file('sha256', ROOT . '/tests/studio-browser.mjs')
        && rcExactMap($studio->files, ['surface' => $kit->executables->{'app-launcher.sh'}, 'surface.bin' => $binary,
            'app/app.php' => $kit->files->{'examples/device/app.php'},
            'lib/plugins/libsurface_plugin_device.so' => $kit->assets->{'linux/libsurface_plugin_device.so'}]),
        'Studio used a different SDK, application or plugin');
    kitLine($log, 'Studio DEB: verified metadata, files and extracted application');
    kitLine($log, 'Studio stopped; independent ZIP launched and accepted input after removing the project');
    kitLine($log, 'PASS Linux clean kit, Android APK, Studio ZIP and DEB');
    return $studio;
}

function confirmShortcut(string $dir, object $kit, string $log): object
{
    $events = readJson("$dir/shortcut/events.json");
    $rgb = $events->pixels;
    ensure($events->status === 'PASS' && $events->sha256 === $kit->files->{'examples/nsh-shortcut/app.php'}
        && $events->events->recorded === 'Recorded: ctrl+k' && str_contains($events->events->initial, 'Unassigned')
        && str_contains($events->events->cleared, 'Unassigned') && $rgb->observed === $rgb->references->correct
        && count(array_unique([$rgb->observed, $rgb->empty, $rgb->references->incorrect])) === 3
        && preg_match('/^[1-9]\d{1,3}x24\+12\+\d{1,4}$/D', $rgb->crop), 'Wrong shortcut events or references');
    $dimensions = null;
    foreach (KIT_SCREENSHOTS as $name) {
        $file = "$dir/shortcut/$name.png";
        [$width, $height, $type] = getimagesize($file);
        $dimensions ??= [$width, $height];
        ensure($type === IMAGETYPE_PNG && $dimensions === [$width, $height] && $width <= 1024 && $height <= 768
            && $width === (int) $rgb->crop + 24 && $height >= (int) explode('+', $rgb->crop)[2] + 24,
            'Missing or mismatched shortcut frame');
        $expected = match ($name) {
            'initial', 'cleared' => $rgb->empty,
            'correct', 'recorded' => $rgb->observed,
            'incorrect' => $rgb->references->incorrect,
            'focused' => null,
        };
        if ($expected !== null) {
            $pixels = output(['convert', $file, '-crop', $rgb->crop, '+repage', '-depth', '8', 'rgb:-']);
            ensure(strlen($pixels) === (int) $rgb->crop * 24 * 3 && hash('sha256', $pixels) === $expected,
                "Wrong shortcut pixels: $name");
        }
    }
    kitLine($log, "Shortcut RGB: $rgb->observed, ctrl+k=$rgb->observed, ctri+k={$rgb->references->incorrect}");
    kitLine($log, 'PASS ShortcutInput: Unassigned, Recorded: ctrl+k, Unassigned');
    return $rgb;
}

function confirmLinux(string $dir, object $kit, string $log): array
{
    kitLine($log, 'PASS retained report: 12 checks, six unsafe destinations rejected');
    $path = "$dir/Selected packages/results.json";
    $retained = readJson($path);
    confirmLinuxProjects($retained, $kit, true);
    kitLine($log, 'Results: ' . $retained->command[3] . '/results.json SHA-256: ' . hash_file('sha256', $path));
    $device = readJson("$dir/device/results.json");
    confirmLinuxProjects($device, $kit, false);
    ensure($device->tests->install->commands[1]->argv !== $retained->tests->install->commands[1]->argv,
        'Reused the Device installation');
    $studio = confirmStudio($dir, $kit, $log);
    $rgb = confirmShortcut($dir, $kit, $log);
    $formats = confirmFormats($dir, $kit->executables->{'surface-core.bin'}, $log);
    return compact('formats', 'studio', 'rgb') + ['device' => 6, 'selected' => 12];
}

function confirmApple(string $dir, object $kit, string $log): array
{
    $analysis = readJson("$dir/apple/sources.json");
    $mac = readJson("$dir/apple/mac.json");
    $ios = readJson("$dir/apple/simulator.json");
    $versions = readJson(ROOT . '/scripts/component-versions.json')->plugins;
    foreach ([$analysis, $mac, $ios] as $row) {
        $names = $row === $ios ? IOS_PROBES : MAC_PROBES;
        ensure($row->status === 'PASS' && $row->host === $mac->host && str_starts_with($row->host, 'Darwin ')
            && str_ends_with($row->host, ' arm64') && $row->source->sha256 === $kit->catalog
            && array_keys((array) $row->source->packages) === $names, 'Wrong Apple package set or host');
        foreach ($names as $slug) {
            $pin = $versions->$slug;
            ensure(rcExactMap($row->source->packages->$slug,
                ['version' => $pin, 'sha256' => $kit->files->{"catalog/packages/$slug-$pin.zip"}]), "Wrong Apple ZIP: $slug");
        }
    }
    ensure($analysis->level === 'analysis' && $analysis->source == $mac->source
        && $ios->packages === IOS_PROBES && $ios->level === 'emulator', 'Wrong Apple analysis or simulator');
    foreach ([$analysis, $mac] as $row) {
        ensure(array_keys((array) $row->cases) === MAC_PROBES, 'Incomplete macOS probe');
        foreach (['macos-probes.php', 'macos-probes.m', 'apple-probe-sources.php'] as $name) {
            ensure($row->inputs->$name === $kit->files->{"checks/$name"}, "Different Apple check: $name");
        }
        foreach ($row->cases as $slug => $case) {
            $files = macInputs(realpath(ROOT . '/plugins'), $slug);
            ensure($case->status === 'PASS' && array_values((array) $case->sources) === array_values($files),
                "Different macOS sources: $slug");
        }
    }
    $current = [];
    iosInputs(realpath(ROOT . '/plugins'), $current);
    $inputs = array_values($current['inputSha256']);
    $actual = array_values((array) $ios->inputSha256);
    sort($inputs, SORT_STRING);
    sort($actual, SORT_STRING);
    ensure($inputs === $actual, 'Unexpected iOS simulator sources');
    kitLine($log, 'PASS macOS clean kit, 85 packages, two standalone exports, macOS and iOS probes');
    return ['mac' => rcMacObservations($mac, null, false), 'simulator' => rcSimulator($ios)];
}

function rehearsalPlan(): array
{
    $common = ['Verify the source and rehearsal mode', 'Check the original observer, replay and every kit file',
        'Collect the exact rehearsal files'];
    $browser = 'Verify two browser deliveries after relocating all inputs';
    return [
        'linux-x64' => ['ubuntu-24.04', [...$common, 'Prepare Linux display, browser, Android and package tools',
            'Run the documented Linux checks and Studio with only loopback networking',
            'Build and verify signed Linux applications', 'Run the Flatpak in a disposable user sandbox']],
        'windows-x64' => ['windows-2022', [...$common, 'Install the Windows kit and check the seven portable launches',
            $browser, 'Install, upgrade, activate and remove a test MSIX']],
        'macos-arm64' => ['macos-15', [...$common, 'Install the macOS kit and exercise its Apple probes',
            $browser, 'Install, upgrade, launch and remove a test PKG']],
    ];
}

function confirmRehearsal(HostedBuild $build, string $root): array
{
    $run = $build->run('rehearsal');
    $rows = $build->latest('rehearsal');
    $skipped = ['native', 'public-kit', 'verify', 'confirm'];
    ensure(count($rows) === count(rehearsalPlan()) + count($skipped), 'Unexpected rehearsal jobs');
    foreach ($skipped as $name) {
        $job = rcOne($rows, $name);
        ensure($job->run_id === $run->id && $job->head_sha === $build->source->sha && $job->conclusion === 'skipped',
            'Wrong rehearsal mode');
    }
    $seen = $confirmed = [];
    foreach (rehearsalPlan() as $platform => [$runner, $steps]) {
        $origin = rehearsalOrigin($build, $platform, static fn($id) => rcApi("jobs/$id/logs", limit: 128 << 20));
        $job = $build->job('rehearsal', "rehearse ($runner, $platform)", $runner, $steps);
        $name = "rehearsed-$platform-{$build->source->sha}-$job->run_attempt";
        $item = $build->upload('rehearsal', $job, $name);
        ensure(!isset($seen[$job->id]) && !isset($seen[$item->id]) && $item->size_in_bytes < (17 << 20), 'Reused or oversized upload');
        $seen[$job->id] = $seen[$item->id] = true;
        $proof = (object) ['run' => $run->id, 'workflow' => $run->workflow_id,
            'job' => rcFields($job, ['id', 'name', 'run_attempt', 'runner_id', 'labels', 'started_at', 'completed_at']),
            'artifact' => rcFields($item, ['name', 'id', 'digest', 'size_in_bytes'])];
        $bytes = rcApi("jobs/$job->id/logs", limit: 128 << 20);
        $proof->job->logSha256 = rcVerifyUpload($proof, $bytes);
        $log = str_replace("\r\n", "\n", $bytes);
        $dir = downloadVerified($proof, "$root/$platform");
        confirmManifest($dir, $platform, $proof->files, $log);
        $kit = confirmKitInput($build, $platform, $origin, $dir, $log);
        $archive = $kit->archive;
        $link = $platform === 'linux-x64' ? 'links/host.json' : 'browser/desktop.json';
        $links = confirmLinks($platform, $archive->sha256, readJson("$dir/$link"), $log);
        if ($platform === 'linux-x64') {
            $checks = confirmLinux($dir, $kit, $log);
        } else {
            $windows = $platform === 'windows-x64';
            $deploy = kitJson("$dir/deployment.json");
            confirmInstaller($deploy, $windows ? 'msix' : 'pkg', $log);
            if ($windows) {
                kitLine($log, 'PASS ShortcutInput: Unassigned');
                kitLine($log, 'PASS Windows clean kit, seven portable launches');
                $checks = ['portable' => rcWindowsLaunches(kitJson("$dir/portable/runtime.json"), $kit->sdk,
                    (array) $kit->assets, (array) $kit->executables)];
            } else {
                $checks = confirmApple($dir, $kit, $log);
            }
            $checks['deployment'] = $deploy;
        }
        $confirmed[$platform] = compact('proof', 'origin', 'archive', 'links', 'checks');
        echo "Confirmed $platform: $archive->sha256\n";
    }
    return $confirmed;
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    ensure(PHP_OS_FAMILY === 'Linux' && getenv('GITHUB_REPOSITORY') === RC_REPO && getenv('RUNNER_ENVIRONMENT') === 'github-hosted'
        && getenv('GH_TOKEN') && getenv('RUNNER_TEMP') && getenv('GITHUB_EVENT_NAME') === 'workflow_dispatch',
        'Expected the hosted observation verifier');
    $root = getenv('RUNNER_TEMP') . '/confirmation';
    ensure(!is_link($root) && !file_exists($root) && mkdir($root, 0700), 'Expected a fresh verification folder');
    $source = verifiedBuildSource(ROOT, getenv('GITHUB_SHA'), getenv('GITHUB_REF_NAME') === 'ci/v1-integration');
    ensure($source->branch === getenv('GITHUB_REF_NAME'), 'Different checkout');
    $pins = json_decode(getenv('BUILD_RUNS'), flags: JSON_THROW_ON_ERROR);
    $build = new HostedBuild($source, $pins, rcGet(...), rcNumber(getenv('KIT_RUN')), rcNumber(getenv('REHEARSAL_RUN')));
    $results = confirmRehearsal($build, $root);
    testReport("$root/confirmation.json", compact('source', 'pins', 'results'));
    echo 'PASS three clean installations: ', hash_file('sha256', "$root/confirmation.json"), "\n";
}
