<?php

declare(strict_types=1);

// Read artifacts as data. All validators come from the pinned Git checkout.
require_once __DIR__ . '/verify-runs.php';
require_once __DIR__ . '/verify-profiles.php';
require_once __DIR__ . '/verify-rebuild.php';
require_once ROOT . '/packages/mobile/check.php';

function downloadVerified(object $receipt, string $dir): string
{
    $item = $receipt->artifact;
    ensure(!file_exists($dir) && !is_link($dir), 'Choose a new download folder');
    directory($dir);
    $zip = "$dir/github.zip";
    echo "$item->name: job {$receipt->job->id}, attempt {$receipt->job->run_attempt}, artifact $item->id $item->digest\n";
    rcApi("artifacts/$item->id/zip", $zip, $item->size_in_bytes);
    $rate = new RcStream();
    ensure(filesize($zip) === $item->size_in_bytes && 'sha256:' . $rate->digest($zip) === $item->digest, 'Corrupt download');
    $data = "$dir/data";
    rcUnpack($zip, $data, RC_JOBS[$item->name][2] ?? null, new RcStream(1));
    $receipt->files = (object) rcInventory($data, $rate);
    echo "$item->name: ", count((array) $receipt->files), " verified files\n";
    return $data;
}

function sdkArtifact(HostedBuild $build, string $name, string $root, ?string &$producerLog = null): string
{
    $receipt = $build->sdkReceipt($name);
    $producerLog = rcApi("jobs/{$receipt->job->id}/logs", limit: 128 << 20);
    $receipt->job->logSha256 = rcVerifyUpload($receipt, $producerLog);
    $data = downloadVerified($receipt, "$root/$name");
    if ($name === 'rc-catalog') {
        rcValidateCatalog($data, readJson(__DIR__ . '/component-versions.json'));
        ensure(hash_file('sha256', "$data/catalog/catalog.json") === $build->pins->catalog, 'Wrong combined catalog');
    }
    writeJson("$root/$name/receipt.json", $receipt);
    ensure(copy("$root/$name/receipt.json", "$root/verified/$name-receipt.json"), 'Cannot save receipt');
    return $data;
}

function mobileProof(HostedBuild $build, string $os, string $root, object $catalog): array
{
    $job = match ($os) {
        'ios' => 'mobile (macos-15, ios, aarch64-apple-ios-sim)',
        'android' => 'mobile (ubuntu-24.04, android, x86_64-linux-android)',
    };
    [$proof, $dir, $log] = secondaryInput($build, 'plugins', $job, "mobile-probes-$os", $root);
    ensure($proof->artifact->size_in_bytes < 65536
        && array_keys((array) $proof->files) === ['probe-1.json', 'probe-2.json']
        && substr_count($log, 'SHA256 digest of downloaded artifact is ' . substr($catalog->artifact->digest, 7)) === 1,
        'Different mobile catalog or observations');
    $lines = [];
    foreach (explode("\n", $log) as $line) {
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d+Z (Mobile project:|Mobile fixture:|WSS phase |Extra phase |PASS (?:ios|android) phase |\{"pass":)/', $line)) {
            $lines[] = rtrim(explode(' ', $line, 2)[1], "\r");
        }
    }
    $peer = static fn($i) => ["WSS phase $i: trust rejection, TLS, HTTP upgrade, masked text and close verified",
        "Extra phase $i: upgrade timeout, retry, binary, ping/pong in both directions and abort verified"];
    $expected = ['Mobile project: 50 managed packages from the producer ZIPs', ...$peer(1), ...$peer(2),
        'Mobile fixture: two PHP processes, simulated callbacks, 110 rejected reports'];
    foreach ([1, 2] as $phase) {
        $path = "$dir/probe-$phase.json";
        ensure(filesize($path) <= 8192, 'Oversized observation');
        $row = readJson($path);
        verifyMobile($row, $os, $phase);
        $raw = json_encode($row, JSON_THROW_ON_ERROR);
        ensure($raw === file_get_contents($path), 'Noncanonical report');
        $expected = [...$expected, ...$peer($phase), $raw, "PASS $os phase $phase: storage, QR, native callbacks and extension inventory"];
        $directory ??= $row->directory;
        ensure($directory === $row->directory, 'Different app container');
        $results[$phase] = (array) rcFields($row, ['archive', 'websocket', 'untrusted', 'storage', 'zipLimit', 'timeout',
            'binary', 'pong', 'invalidPing', 'abort', 'cacheCleared', 'label', 'display', 'grid', 'west', 'distanceMeters',
            'localTime', 'startError', 'pauseError', 'resumeError', 'stopError', 'cancelAudio', 'cancelSensors',
            'invalidInputs']) + ['portable' => count($row->portable), 'sample' => is_object($row->sample) ? 'observed' : 'unavailable'];
        ensure(copy($path, "$root/verified/$os-$phase.json"), 'Cannot retain mobile observations');
    }
    ensure($lines === $expected, 'Wrong peer sequence or mismatched native observations');
    return compact('proof', 'results');
}

function catalogProof(string $root, string $data): array
{
    $rebuilt = "$root/rebuilt";
    run([PHP_BINARY, '-d', 'date.timezone=UTC', 'scripts/package-catalog.php', "$rebuilt/catalog",
        '--dev-client', 'tools/local-dev-client'], ROOT);
    $budget = new RcStream();
    ensure(rcInventory($rebuilt, $budget) === rcInventory($data, $budget), 'Different rebuilt catalog');
    $api = [];
    foreach (readJson("$data/catalog/catalog.json")->packages as $name => $entry) {
        $slug = basename($name);
        if ($slug === 'dev-client') {
            continue;
        }
        $zip = apkFile("$data/catalog/packages/$slug-$entry->version.zip");
        $methods = [];
        foreach (rcZipMembers($zip, true) as $file => [$index, , $size]) {
            rcZipDigest($zip, $index, $budget);
            if (!str_starts_with($file, 'src/') || !str_ends_with($file, '.php')) {
                continue;
            }
            ensure($size <= 1048576, 'Oversized source');
            $php = $zip->getFromIndex($index);
            if (in_array("$slug/$file", ['websocket/src/Frames.php', 'websocket/src/Handshake.php',
                'pdf/src/TrueType.php', 'qr-generator/src/Codewords.php'], true) && str_contains($php, '@internal')) {
                continue;
            }
            $tokens = array_values(array_filter(PhpToken::tokenize($php, TOKEN_PARSE), fn($t) => !$t->isIgnorable()));
            $public = true;
            foreach ($tokens as $n => $token) {
                if ($token->is([T_PRIVATE, T_PROTECTED])) {
                    $public = false;
                } elseif ($token->is([T_PUBLIC, ';', '{', '}'])) {
                    $public = true;
                } elseif ($public && $token->is(T_FUNCTION) && $tokens[$n + 1]->is(T_STRING)) {
                    $method = $tokens[$n + 1]->text;
                    ensure(!isset($methods[$method]), "Ambiguous public API: $name/$method");
                    $methods[$method] = "$file:$token->line";
                }
            }
        }
        $zip->close();
        ensure($methods !== [], "Missing API: $name");
        $api[$slug] = $methods;
    }
    $portable = require ROOT . '/packages/portable.php';
    $counts = array_map('count', $api);
    $new = array_sum(array_intersect_key($counts, $portable));
    ensure(count($api) === 84 && count($portable) === 31 && $new === 82 && array_sum($counts) === 271,
        'Review public API inventory');
    echo "Rebuilt 85 ZIPs, counted 271 public methods in 84 plugins; $new in the 31 portable plugins\n";
    return ['catalog' => $budget->digest("$data/catalog/catalog.json"), 'methods' => $api, 'count' => array_sum($counts)];
}

function verifySuite(HostedBuild $build, string $root, string $suite): array
{
    if ($suite === 'runs') {
        return runProof($build);
    }
    if ($suite === 'apple') {
        foreach (['macos', 'ios'] as $os) {
            $data = sdkArtifact($build, "rc-$os-probes", $root);
            $result[$os] = rcApple(readJson("$data/probes.json"), $os);
        }
        $data = sdkArtifact($build, 'ios-native-smoke', $root, $producerLog);
        $result['simulator'] = rcIosCheck($data);
        ensure(file_get_contents("$data/ios-verified.json") === testReportJson($result['simulator']), 'Different iOS observations');
        $result['recovery'] = rcIosRecovery($producerLog, $result['simulator']['pairing']->iPad);
        echo 'Verified iPad recovery after a ', $result['recovery']['pollMs'], " ms poll\n";
        return $result;
    }
    $data = sdkArtifact($build, 'rc-catalog', $root, $producerLog);
    if ($suite === 'plugins') {
        require_once __DIR__ . '/verify-media.php';
        $result = catalogProof($root, $data);
        $result['split'] = splitProof($build, $root, $data);
        foreach (['android', 'ios'] as $os) {
            $result[$os] = mobileProof($build, $os, $root, $result['split']['proof']);
            $result['media'][$os] = mediaProof($build, $os, $root, $result['split']['proof'], $result[$os]['proof']);
        }
        return $result;
    }
    if ($suite === 'sources') {
        require_once __DIR__ . '/verify-sources.php';
        $result = restoreProof($build->source, $root, $data, $build->pins->catalog);
        matchSourceRestore($producerLog, $result);
        echo "Source manifest and checksums match the isolated producer\n";
        return $result;
    }
    foreach (kitInputNames($suite) as $name) {
        if ($name !== 'rc-catalog') {
            sdkArtifact($build, $name, $root);
        }
        $pins[$name] = hash_file('sha256', "$root/$name/receipt.json");
        $digest = substr(readJson("$root/$name/receipt.json")->artifact->digest, 7);
        directory("$root/originals");
        ensure(link("$root/$name/github.zip", "$root/originals/$digest.zip"), 'Cannot preserve original input');
    }
    if ($suite === 'linux-x64') {
        $profiles = profileProof($build, $root, $data, readJson("$root/linux-sdk/receipt.json"));
        testReport("$root/verified/profiles.json", ['source' => $build->source, 'result' => $profiles]);
    }
    return verifiedKit($build->source, $suite, $build->pins->sdk, $root, "$root/verified", $pins);
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    [, $suite, $root] = $argv;
    $pins = json_decode(getenv('BUILD_RUNS'), flags: JSON_THROW_ON_ERROR);
    ensure(getenv('GITHUB_ACTIONS') === 'true' && getenv('GITHUB_REPOSITORY') === RC_REPO
        && getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_SHA') === $pins->sha
        && $root === getenv('RUNNER_TEMP') . '/verify' && !file_exists($root) && !is_link($root),
        'Expected a fresh disposable workspace and an explicit commit');
    $source = verifiedBuildSource(ROOT, $pins->sha, getenv('GITHUB_REF_NAME') === 'ci/v1-integration');
    ensure($source->branch === getenv('GITHUB_REF_NAME'), 'Mismatched checkout and workflow');
    $build = new HostedBuild($source, $pins, rcGet(...));
    echo 'Observer inputs SHA-256: ', $build->inputDigest(), "\n";
    directory("$root/verified");
    $result = verifySuite($build, $root, $suite);
    $report = "$root/verified/$suite.json";
    testReport($report, compact('source', 'suite', 'result'));
    $pin = hash_file('sha256', $report);
    echo "PASS $suite $pin\n";
    ensure(file_put_contents(getenv('GITHUB_OUTPUT'), "report=$pin\n", FILE_APPEND) > 0, 'Cannot pin verifier result');
}
