<?php

declare(strict_types=1);

// Only validators from the pinned checkout run here. Never load PHP from an artifact.
const COMMIT = '7068930e4a00845854f5fa986cafa22b4b4514af';
const PRODUCER = 52613453353;
const PLUGINS_RUN = 52613453366;
const EXTRA_RUN = 52618932380;
const EXTRA_CATALOG = 'ddd3f646d8403da1585df98f3274de75bb8630449189f74ce75f729d4451422a';
const PROFILE_RUN = 52618144829;
const WEB_RUN = 52613550276;
const GO_RUN = 52613550187;
const BASELINE = '04e12d9d4d29e58d577efb34daad36ff1ce3fb95';
const BASELINE_RUN = 52603559517;
const GENERATION = 'e356f6522c1ac3e4d6cb8d5d2e85a5ef7145b5da1af886cd0dc1ab4e807251fa';
const LINUX_DOWNLOAD = '36da441b48671d458997f8867551962fd7be9255cbed570300a834c0f376d35d';
require_once getcwd() . '/scripts/rc-kit.php';
require_once ROOT . '/packages/mobile/check.php';

function originalJob(object $source, int $id, string $name, string $runner, ?array $checks = null): array
{
    static $runs = [], $history = [], $artifacts = [];
    [$workflow, $file, $event] = match ($id) {
        52630920335, 52630695762 => [473544598, 'verify-rc6', 'push'],
        52627054109, 52627974899, 52637150678 => [473572705, 'rc6-rehearse', 'push'],
        52635396256, 52631717098 => [473624151, 'rc6-installers', 'push'],
        52636376737 => [473594181, 'rc6-formats', 'push'],
        52633119363 => [473611375, 'rc6-desktop', 'push'],
        52709420789 => [474067259, 'rc6-operations', 'push'],
        WEB_RUN => [446470115, 'native-sdk', 'workflow_dispatch'],
        GO_RUN => [446470113, 'android-native', 'workflow_dispatch'],
        PROFILE_RUN => [460705971, 'desktop-probes', 'workflow_dispatch'],
        PLUGINS_RUN, EXTRA_RUN => [470483903, 'v1-plugins', 'push'],
        PRODUCER, BASELINE_RUN => [RC_WORKFLOW, 'rc', 'push'],
    };
    $run = $runs[$id] ??= rcGet("runs/$id");
    rcRepository($run);
    ensure($run->id === $id && $run->head_sha === $source->sha && $run->head_commit->tree_id === $source->tree
        && $run->head_branch === $source->branch && $run->event === $event
        && $run->workflow_id === $workflow && $run->path === ".github/workflows/$file.yml"
        && $run->run_attempt >= 1 && $run->run_attempt <= 10, 'Wrong producer');
    $latest = null;
    for ($attempt = $run->run_attempt; $attempt >= 1; --$attempt) {
        $jobs = $history[$id][$attempt] ??= rcList(rcGet("runs/$id/attempts/$attempt/jobs?per_page=100"), 'jobs');
        $job = rcOne($jobs, $name);
        ensure($job->run_attempt === $attempt && $job->run_id === $id && $job->head_sha === $source->sha
            && $job->head_branch === $source->branch && $job->labels === [$runner]
            && $job->status === 'completed' && $job->conclusion === 'success'
            && $job->runner_group_name === 'GitHub Actions' && $job->runner_id > 0, "Unverified job: $name");
        $execution = rcFields($job, ['name', 'steps', 'started_at', 'completed_at', 'runner_id', 'runner_name']);
        $latest ??= $execution;
        ensure($execution == $latest, 'Different producer across attempts');
        if ($job->runner_group_id === 0) {
            break;
        }
        ensure($job->runner_group_id === null && rcTimestamp($job->created_at) > rcTimestamp($job->completed_at),
            'Invalid copied job');
    }
    ensure($attempt >= 1 && rcTimestamp($job->created_at) <= rcTimestamp($job->started_at), 'No original execution');
    $steps = $checks ?? match ($id) {
        PROFILE_RUN => ['Check the public Linux SDK producer and exact commit', 'Prepare test dependencies',
            'Test the public release in a disposable loopback namespace'],
        PLUGINS_RUN, EXTRA_RUN => $name === 'catalogs'
            ? [$id === EXTRA_RUN ? 'Run if [[ "$GITHUB_REF_NAME" == ci/rc6-mobile-api ]]; then'
                : 'Run php -d date.timezone=UTC scripts/package-catalog.php delivery/catalog --group mirrors --dev-client tools/local-dev-client']
            : ['Install supported candidates and test the two-launch fixture', $runner === 'macos-15'
                ? 'Test both launches on the iPhone simulator' : 'Test persistence and simulated battery transitions on Android'],
        default => rcJobPolicy(false)[$name][1],
    };
    foreach ($steps as $step) {
        $item = rcOne($job->steps, $step);
        ensure($item->status === 'completed' && $item->conclusion === 'success', "Missing step: $step");
    }
    $items = $artifacts[$id] ??= rcList(rcGet("runs/$id/artifacts?per_page=100"), 'artifacts');
    return [$run, $job, array_filter($items, fn($item) => rcTimestamp($item->created_at) >= rcTimestamp($job->started_at)
        && rcTimestamp($item->created_at) <= rcTimestamp($job->completed_at))];
}

function downloadVerified(object $receipt, string $dir): string
{
    $item = $receipt->artifact;
    directory($dir);
    $zip = "$dir/github.zip";
    echo "$item->name: job {$receipt->job->id}, attempt {$receipt->job->run_attempt}, artifact $item->id $item->digest\n";
    rcApi("artifacts/$item->id/zip", $zip, $item->size_in_bytes);
    $rate = new RcStream();
    ensure(filesize($zip) === $item->size_in_bytes && 'sha256:' . $rate->digest($zip) === $item->digest, 'Corrupt download');
    echo "Verified $item->name download: $item->size_in_bytes bytes\n";
    $data = "$dir/data";
    rcUnpack($zip, $data, RC_JOBS[$item->name][2] ?? null, new RcStream(1));
    $receipt->files = (object) rcInventory($data, $rate);
    echo "$item->name inventory: ", count((array) $receipt->files), " files\n";
    unlink($zip);
    return $data;
}

function candidateArtifact(object $source, string $name, string $root, int $id = PRODUCER): string
{
    [$producer, $runner] = RC_JOBS[$name];
    [$run, $job, $items] = originalJob($source, $id, $producer, $runner);
    $receipt = rcMetadata($id, $source->sha, $name, $run, [$job], $items, readJson(ROOT . '/scripts/component-versions.json'));
    if ($id === BASELINE_RUN) {
        ensure($name === 'linux-sdk' && $source->sha === BASELINE && $job->id === 162787924413
            && $receipt->artifact->id === 18180583563
            && $receipt->artifact->digest === 'sha256:a638b064ce2c6a4a90abc39bf761adb4ee413307803c7fe24f12712f5933f6d5',
            'Different benchmark baseline');
    } elseif ($name === 'ios-native-smoke') {
        ensure($job->id === 162831994223 && $job->run_attempt === 2 && $receipt->artifact->id === 18190252775
            && $receipt->artifact->digest === 'sha256:d0c5042408d4cc5efcbfa2ac3bc01bb570d8895e357e7e88cb034a079bd213a9',
            'Different candidate iOS simulator apps');
    } elseif ($name === 'macos-native-smoke') {
        ensure($job->id === 162831994696 && $receipt->artifact->id === 18187239838
            && $receipt->artifact->digest === 'sha256:51f39b7c0660becb87e185965e7a808c66ff7fa0d700b84e769c046e438b268f',
            'Different candidate macOS SDK');
    } elseif ($name === 'rc-ios-probes') {
        ensure($job->id === 162831993801 && $receipt->artifact->id === 18188485584
            && $receipt->artifact->digest === 'sha256:93d884d039bf1a1da8411c41730fefbf00563de3cc09039e5772d59f7f4f8c95',
            'Different iOS probes');
    } elseif ($name === 'linux-sdk') {
        ensure($job->id === 162822032657 && $receipt->artifact->id === 18185907577
            && $receipt->artifact->digest === 'sha256:' . LINUX_DOWNLOAD,
            'Different candidate Linux SDK');
    } elseif ($name === 'windows-sdk') {
        ensure($job->id === 162810048672 && $receipt->artifact->id === 18184779001
            && $receipt->artifact->digest === 'sha256:be3e66d948846d89c12ae156ec84e385d565e8fae44a9e74cc7c61e578de7d05',
            'Different candidate Windows SDK');
    }
    $receipt->job->logSha256 = rcVerifyUpload($receipt, rcApi("jobs/$job->id/logs", limit: 128 << 20));
    $data = downloadVerified($receipt, "$root/$name");
    if ($name === 'rc-catalog') {
        rcValidateCatalog($data, readJson(ROOT . '/scripts/component-versions.json'));
        ensure(hash_file('sha256', "$data/catalog/catalog.json") === GENERATION, 'Wrong combined catalog');
    }
    writeJson("$root/$name/receipt.json", $receipt);
    ensure(copy("$root/$name/receipt.json", "$root/verified/$name-receipt.json"), 'Cannot save receipt');
    return $data;
}

function mobileProof(object $source, string $os, string $root, int $id = PLUGINS_RUN): array
{
    $extra = $id === EXTRA_RUN;
    [$runner, $arch] = $os === 'ios' ? ['macos-15', 'aarch64-apple-ios-sim'] : ['ubuntu-24.04', 'x86_64-linux-android'];
    [$run, $job, $items] = originalJob($source, $id, "mobile ($runner, $os, $arch)", $runner);
    $item = rcOne($items, "mobile-probes-$os");
    $origin = $item->workflow_run;
    ensure($origin->id === $id && $origin->head_sha === $source->sha && $origin->head_branch === $source->branch
        && $origin->head_repository_id === RC_REPO_ID && $origin->repository_id === RC_REPO_ID
        && !$item->expired && $item->size_in_bytes > 0 && $item->size_in_bytes < 65536, 'Wrong mobile artifact');
    $proof = (object) ['source' => $source, 'run' => $run->id, 'workflow' => $run->workflow_id,
        'job' => rcFields($job, ['id', 'name', 'run_attempt', 'runner_id', 'labels', 'started_at', 'completed_at']),
        'artifact' => rcFields($item, ['name', 'id', 'digest', 'size_in_bytes'])];
    $log = rcApi("jobs/$job->id/logs", limit: 128 << 20);
    $proof->job->logSha256 = rcVerifyUpload($proof, $log);
    $data = downloadVerified($proof, "$root/$os");
    ensure(count((array) $proof->files) === 2, 'Expected exactly two observations');
    $lines = [];
    foreach (explode("\n", $log) as $line) {
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d+Z (Mobile project:|Mobile fixture:|WSS phase |Extra phase |PASS (?:ios|android) phase |\\{"pass":)/', $line)) {
            $lines[] = rtrim(explode(' ', $line, 2)[1], "\r");
        }
    }
    if ($extra) {
        [$jobId, $artifactId, $digest] = match ($os) {
            'ios' => [162828311083, 18185969019, '122c3a07971998a6ec9b53544b418ae2f15c5e02286f8457df3eabd8b8df52be'],
            'android' => [162828311189, 18186224760, '0805ff692a08ac1b0ed85bc0506e35b16091fdb42ba71a5cf64101252f1fa1bf'],
        };
        ensure($job->id === $jobId && $job->run_attempt === 1 && $item->id === $artifactId
            && $item->digest === "sha256:$digest", "Changed extended $os proof");
        ensure(substr_count($log, 'SHA256 digest of downloaded artifact is ' . EXTRA_CATALOG) === 1,
            'Wrong input catalog for extended probes');
    }
    $peer = fn($i) => ["WSS phase $i: trust rejection, TLS, HTTP upgrade, masked text and close verified",
        ...($extra ? ["Extra phase $i: upgrade timeout, retry, binary, ping/pong in both directions and abort verified"] : [])];
    $expected = ['Mobile project: 50 managed packages from the producer ZIPs', ...$peer(1), ...$peer(2),
        'Mobile fixture: two PHP processes, simulated callbacks, ' . ($extra ? 84 : 72) . ' rejected reports'];
    foreach ([1, 2] as $phase) {
        $path = "$data/probe-$phase.json";
        ensure(filesize($path) <= 8192, 'Oversized observation');
        $row = readJson($path);
        verifyMobile($row, $os, $phase);
        $raw = json_encode($row, JSON_THROW_ON_ERROR);
        ensure($raw === file_get_contents($path), 'Noncanonical report');
        $expected = [...$expected, ...$peer($phase), $raw, "PASS $os phase $phase: storage, QR, native callbacks and extension inventory"];
        $results[$phase] = ['archive' => $row->archive, 'websocket' => $row->websocket, 'untrusted' => $row->untrusted,
            'storage' => $row->storage, 'portable' => count($row->portable)];
        if ($extra) {
            $checks = ['zipLimit' => true, 'timeout' => 'upgrading', 'binary' => bin2hex("$phase\xff\0"),
                'pong' => "ping-$phase", 'invalidPing' => true, 'abort' => 'closed'];
            foreach ($checks as $key => $value) {
                ensure(($row->$key ?? null) === $value, "Invalid $os phase $phase: $key");
            }
            $results[$phase] += $checks;
        }
        $directory ??= $row->directory;
        ensure($directory === $row->directory, 'Different app container');
    }
    ensure($lines === $expected, 'Wrong peer sequence or mismatched native observations');
    return ['proof' => $proof, 'results' => $results];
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
        $zip = new ZipArchive();
        ensure($zip->open("$data/catalog/packages/$slug-$entry->version.zip", ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true,
            "Wrong ZIP: $slug");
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
    echo 'Rebuilt 85 ZIPs, counted ', array_sum($counts), " public methods in 84 plugins; $new in the 31 portable plugins\n";
    return ['catalog' => GENERATION, 'methods' => $api, 'count' => array_sum($counts)];
}

umask(0077);
[, $suite, $root] = $argv;
$benchmark = in_array($suite, ['bench5', 'bench6'], true);
$baseline = $suite === 'bench5';
ensure(getenv('GITHUB_ACTIONS') === 'true' && getenv('GITHUB_REPOSITORY') === RC_REPO
    && $root === getenv('RUNNER_TEMP') . '/' . ($benchmark ? $suite : 'verify') && !file_exists($root),
    'Expected a fresh disposable workspace');
$source = rcPinnedSource(ROOT, $baseline ? BASELINE : COMMIT);
directory("$root/verified");
if ($benchmark) {
    $data = candidateArtifact($source, 'linux-sdk', $root, $baseline ? BASELINE_RUN : PRODUCER);
    $kit = "$data/release";
    $sdk = (new RcStream())->digest("$kit/surface-sdk-linux-x64.zip");
    ensure(file_get_contents("$kit/install-linux-x64.txt") === "$source->version $sdk\n"
        && hash_file('sha256', "$kit/install.sh") === hash_file('sha256', ROOT . '/installer/install.sh'),
        'Different installer or SDK manifest');
    $result = compact('sdk');
} elseif ($suite === 'operations-windows-x64') {
    // The macOS job failed during codesign. Only the unmodified Windows kit
    // ran this export twice. Do not credit a future SDK fix to this delivery.
    require_once __DIR__ . '/rc6-operations-proof.php';
    $data = candidateArtifact($source, 'rc-catalog', $root);
    $result = operationsProof($root, 'windows-x64', "$data/catalog", [
        52709420789, 163127702446, 18223844231, 'a2cd33dacc60bcb41e057254ec592af42298d95cfd802ed1d97b52ff88864ee9',
        '8f99f7bdc78fcb694d1f6949294e7253bc8c13ec', 'b69e54b485669c3ad832672aeaa38799fcd8e758',
        '4c13d58e5fda27ef0ace59dcb308e71848b1ddd291fa4f161fdea5c4ac0eb2df',
    ]);
} elseif ($suite === 'deployments') {
    require_once __DIR__ . '/rc6-host-proof.php';
    require_once __DIR__ . '/rc6-deployments.php';
    $result = deploymentProofs($root, $source);
} elseif ($suite === 'rebuild-index') {
    require_once __DIR__ . '/rc6-index.php';
    $result = rebuildIndex($source, $root);
    $zip = "$root/rc-catalog.zip";
    $item = $result['inputs']['rc-catalog'];
    ensure($item['id'] === 18183118107 && $item['bytes'] === 820891, 'Unexpected catalog input');
    rcApi("artifacts/$item[id]/zip", $zip, $item['bytes']);
} elseif (str_starts_with($suite, 'replay-')) {
    require_once __DIR__ . '/rc6-rebuild.php';
    $target = substr($suite, 7);
    $pins = [];
    foreach (rebuildInputs($target) as $name) {
        candidateArtifact($source, $name, $root);
        $pins[$name] = hash_file('sha256', "$root/$name/receipt.json");
    }
    $result = compact('target', 'pins');
} elseif (str_starts_with($suite, 'host-')) {
    require_once __DIR__ . '/rc6-host-proof.php';
    $result = hostProof(substr($suite, 5), $root);
    // A partial rerun can copy earlier successful jobs. Check the producer
    // and original upload for each platform, including the fourth Mac attempt.
    [$job, $attempt, $upload, $digest] = match ($suite) {
        'host-linux-x64' => [162889661502, 1, 18194162751, '02ba32fad0eaa96aae0be37a6950d3df42f55c5e04ec5a64399f063402bac7f7'],
        'host-windows-x64' => [162876188957, 1, 18192971538, 'f4576c6615694ed23e31b679c300b80882281412ba68e233593fd51a18f003e7'],
        'host-macos-arm64' => [163111039869, 4, 18222277789, '0dc524eba746ee0ee4d0b7510be0cfd511c10c66f0981ab1462fb1ac1983b4f5'],
    };
    $original = $result['proof'];
    ensure($original->job->id === $job && $original->job->run_attempt === $attempt
        && $original->artifact->id === $upload && $original->artifact->digest === "sha256:$digest",
        'Wrong original desktop job or upload');
} elseif ($suite === 'samples') {
    require_once __DIR__ . '/rc6-samples.php';
    $result = checkSamples($root);
} elseif ($suite === 'sources') {
    require_once __DIR__ . '/rc6-restore.php';
    $result = restoreProof($source, $root, candidateArtifact($source, 'rc-catalog', $root));
} elseif ($suite === 'runs') {
    require_once __DIR__ . '/rc6-profiles.php';
    require_once __DIR__ . '/rc6-runs.php';
    $result = runProof($source);
} elseif ($suite === 'catalog') {
    $result = catalogProof($root, candidateArtifact($source, 'rc-catalog', $root));
    $result['php'] = rcFetchRun($source, 52613453436, true);
} elseif ($suite === 'profiles' || $suite === 'split') {
    require_once __DIR__ . '/rc6-profiles.php';
    $data = candidateArtifact($source, 'rc-catalog', $root);
    $result = $suite === 'split' ? splitProof($source, $root, $data) : profileProof($source, $root, $data);
} elseif (in_array($suite, ['mobile-ios', 'mobile-android'], true)) {
    $result = mobileProof($source, substr($suite, 7), $root);
} elseif ($suite === 'extended') {
    require_once __DIR__ . '/rc6-profiles.php';
    $tests = (object) ['sha' => '0349634b116ac025fd685691210698cecdf19ce9', 'branch' => 'ci/rc6-mobile-api',
        'tree' => '26233a8e00299af1512dcaa91ca9c89802f9640c', 'version' => $source->version];
    $data = candidateArtifact($source, 'rc-catalog', $root);
    $result = splitProof($tests, $root, $data, EXTRA_RUN);
    ensure($result['proof']->artifact->digest === 'sha256:' . EXTRA_CATALOG, 'Unexpected extended probe catalog');
    foreach (['android', 'ios'] as $os) {
        $result[$os] = mobileProof($tests, $os, $root, EXTRA_RUN);
        echo "$os: ", json_encode($result[$os]['results'], JSON_THROW_ON_ERROR), "\n";
    }
} elseif (in_array($suite, ['rc-macos-probes', 'rc-ios-probes'], true)) {
    $data = candidateArtifact($source, $suite, $root);
    $result = rcApple(readJson("$data/probes.json"), explode('-', $suite)[1]);
} elseif ($suite === 'ios-native-smoke') {
    $data = candidateArtifact($source, $suite, $root);
    $result = rcIosCheck($data);
    ensure(file_get_contents("$data/ios-verified.json") === testReportJson($result), 'Different iOS observations');
    foreach (['counter' => '8d24dd73fdaa4321f30ad8c2f4c6418e136e5424f1bf46bf1f284b370faffabc',
        'go' => '975eac3b8d3433894332f3cd50a1484552f2d68b1bbc784958e1424cee5e7e88'] as $app => $digest) {
        ensure($result[$app]['archive'] === $digest, "Changed iOS app: $app");
        echo "Verified $app $digest ", json_encode($result[$app]['bytes']), "\n";
    }
} else {
    ensure(isset(RC_TARGETS[$suite]), 'Unknown target');
    $inputs = [RC_TARGETS[$suite], 'rc-catalog'];
    if ($suite === 'linux-x64') {
        $inputs[] = 'rc-installed-desktop';
    }
    foreach ($inputs as $name) {
        $folders[$name] = candidateArtifact($source, $name, $root);
        $pins[$name] = hash_file('sha256', "$root/$name/receipt.json");
    }
    [$roots, $origins] = rcKitReceipts($root, $source, PRODUCER, $pins, $inputs);
    echo "Verified receipt inventories for $suite\n";
    [$entries, $result] = rcPrepareKit(ROOT, $source, $suite, PRODUCER, $roots);
    // The original RC.6 builder predates the offline guide supplement.
    require_once __DIR__ . '/rc6-guides.php';
    rcCompleteGuides($entries, $result, ROOT, $source);
    echo "Verified $suite SDK $result[sdk] and catalog $result[catalog]\n";
    $result['origins'] = $origins;
    if ($suite === 'linux-x64') {
        $android = candidateArtifact($source, 'rc-installed-android', $root);
        $result['android'] = rcInstalledReport('android', COMMIT, $roots['linux-sdk'], $android);
        echo "Verified installed desktop and Android observations\n";
    }
    $result['archive'] = rcKitArchive("$root/verified", rcIdentity($source->version, $suite), $entries, $result['files']);
    ensure($result['archive']['checksums'] === hash('sha256', rcKitSums($result['files'])), 'Changed kit checksums');
    echo json_encode($result['archive'], JSON_THROW_ON_ERROR), "\n";
}
$report = "$root/verified/$suite.json";
testReport($report, compact('source', 'suite', 'result'));
echo "PASS $suite ", hash_file('sha256', $report), "\n";
