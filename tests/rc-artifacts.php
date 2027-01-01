<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-support.php';

$hosted = [
    'SURFACE_CI_ARCHIVES' => '1',
    'GITHUB_ACTIONS' => 'true',
    'GITHUB_REPOSITORY' => RC_REPO,
    'GITHUB_REPOSITORY_ID' => (string) RC_REPO_ID,
    'RUNNER_ENVIRONMENT' => 'github-hosted',
];
ensure(RcStream::multiplier($hosted) === 32 && RcStream::multiplier([]) === 1, 'Wrong archive budget');
foreach ($hosted as $key => $_) {
    $incomplete = $hosted;
    unset($incomplete[$key]);
    $changed = [$key => 'other'] + $hosted;
    ensure(RcStream::multiplier($incomplete) === 1, "Unexpected fast path without $key");
    ensure(RcStream::multiplier($changed) === 1, "Unexpected fast path with different $key");
}
rcRefuse(fn() => new RcStream(0), '1 to 3 MiB/s');
rcRefuse(fn() => new RcStream(4), '1 to 3 MiB/s');

[$pins, $source, $run] = rcFixture();
$job = rcFixtureJobs($source)['source'];
$item = (object) [
    'id' => 30,
    'name' => 'rc-catalog',
    'size_in_bytes' => 100,
    'digest' => 'sha256:' . str_repeat('f', 64),
    'expired' => false,
    'created_at' => '2026-01-01T12:00:10Z',
    'workflow_run' => (object) [
        'head_branch' => $source->branch,
        'head_sha' => $source->sha,
        'repository_id' => RC_REPO_ID,
        'head_repository_id' => RC_REPO_ID,
        'id' => 42,
    ],
];
$receipt = fn($workflow = null, $jobs = null, $items = null) => rcMetadata(
    42,
    $source->sha,
    'rc-catalog',
    $workflow ?? $run,
    $jobs ?? [$job],
    $items ?? [$item],
    $pins,
);
ensure($receipt()->version === $pins->sdk, 'Incorrect RC version');
$roots = array_keys((array) $pins->plugins);
$mixed = rcChange($pins, ['go' => '1.0.0-rc.2']);
rcRefuse(fn() => validateCandidate('release/1.0.0', $mixed, $roots), 'Non-stable component');
$mixed = rcChange($pins, ['plugins' => rcChange($pins->plugins, ['camera' => '1.0.0-rc.2'])]);
rcRefuse(fn() => validateCandidate('release/1.0.0', $mixed, $roots), 'Non-stable plugin');
$integration = 'ci/v1-integration';
$base = rcChange($pins, ['sdk' => '1.0.0-rc.6', 'studio' => '1.0.0-rc.6']);
ensure(
    validateIntegration($integration, $source->sha, $base, $roots) === "integration-$source->sha",
    'Integration builds need a commit identity',
);
rcRefuse(fn() => validateIntegration($integration, 'HEAD', $base, $roots), 'integration source');
rcRefuse(fn() => validateIntegration($integration, $source->sha, $base, array_slice($roots, 1)), 'plugin list');
rcRefuse(fn() => validateIntegration($source->branch, $source->sha, $base, $roots), 'integration source');
rcRefuse(fn() => validateCandidate($integration, $base, $roots), 'exact RC branch');
rcRefuse(fn() => $receipt(rcChange($run, ['head_branch' => $integration])), 'exact RC branch');
$testRun = rcChange($run, ['head_branch' => $integration]);
$testItem = rcChange($item, ['workflow_run' => rcChange($item->workflow_run, ['head_branch' => $integration])]);
$testProof = integrationMetadata(42, $source->sha, 'rc-catalog', $testRun, [$job], [$testItem], $base);
ensure(
    $testProof->version === "integration-$source->sha"
    && $testProof->sdk === $base->sdk
    && $testProof->channel === 'integration'
    && $testProof->distributable === false,
    'A test receipt must be distinct from the release',
);
rcRefuse(fn() => integrationMetadata(42, $source->sha, 'rc-catalog', $run, [$job], [$item], $base));
rcRefuse(fn() => integrationMetadata(42, $source->sha, 'rc-catalog', $testRun, [$job], [$item], $base));
rcRefuse(fn() => integrationMetadata(42, str_repeat('c', 40), 'rc-catalog', $testRun, [$job], [$testItem], $base));
foreach ([
    '1.0.0',
    '1.0.1',
    '1.0.0-beta.2',
    '1.0.0-rc.0',
    '1.0.0-rc.01',
    "1.0.0-rc.1\n",
    '1.0.0-rc.100',
    '1.0.0-rc.2+build',
    '1.0.0-rc.١',
] as $version) {
    rcRefuse(fn() => validateCandidate(
        "ci/rc/$version",
        rcChange($pins, ['sdk' => $version]),
        $roots,
    ), 'exact RC branch');
}
foreach (['main', 'refs/tags/v1.0.0', $source->branch . '3', $source->branch . '/foo'] as $ref) {
    rcRefuse(fn() => validateCandidate($ref, $pins, $roots), 'exact RC branch');
}
rcRefuse(fn() => validateCandidate($source->branch, $pins, array_slice($roots, 1)), 'plugin list');
foreach ([
    ['event' => 'pull_request'],
    ['id' => 16],
    ['head_branch' => 'main'],
    ['head_sha' => str_repeat('b', 40)],
    ['path' => '.github/workflows/php-tests.yml'],
    ['workflow_id' => 0],
    ['head_commit' => rcChange($run->head_commit, ['tree_id' => 'unknown'])],
    ['head_repository' => rcChange($run->head_repository, ['private' => true])],
    ['repository' => rcChange($run->repository, ['full_name' => 'some/fork'])],
] as $change) {
    rcRefuse(fn() => $receipt(rcChange($run, $change)));
}
foreach ([
    ['conclusion' => 'failure'],
    ['status' => 'in_progress'],
    ['labels' => ['self-hosted']],
    ['run_attempt' => 3],
    ['runner_group_name' => 'custom'],
    ['runner_group_id' => 55],
    ['head_sha' => str_repeat('b', 40)],
    ['run_id' => 99],
    ['name' => 'other'],
] as $change) {
    rcRefuse(fn() => $receipt(jobs: [rcChange($job, $change)]));
}
rcRefuse(fn() => $receipt(jobs: [$job, $job]));
foreach ([
    ['expired' => true],
    ['size_in_bytes' => 0],
    ['size_in_bytes' => RC_LIMIT + 1],
    ['digest' => 'n/a'],
    ['name' => 'other'],
    ['created_at' => '2026-01-01T12:01:01Z'],
    ['created_at' => '2026-01-01T11:59:59Z'],
    ['workflow_run' => rcChange($item->workflow_run, ['head_repository_id' => 0])],
] as $change) {
    rcRefuse(fn() => $receipt(items: [rcChange($item, $change)]));
}
$log =
    'T SHA256 digest of uploaded artifact is '
    . str_repeat('f', 64)
    . "\nT Finalizing artifact upload\n"
    . "T Artifact rc-catalog successfully finalized. Artifact ID 30\n"
    . "T Artifact download URL: https://github.com/SurfacePHP/surface/actions/runs/42/artifacts/30\n";
ensure(rcVerifyUpload($receipt(), $log) === hash('sha256', $log), 'Unexpected log hash');
$other = str_replace(['rc-catalog', '30', str_repeat('f', 64)], ['other', '31', str_repeat('a', 64)], $log);
foreach ([$other . $log, $log . $other, str_replace("\n", "\r\n", $other . $log)] as $several) {
    ensure(rcVerifyUpload($receipt(), $several) === hash('sha256', $several), 'Lost a separate upload');
}
foreach ([
    '',
    $log . $log,
    str_replace('30', '31', $log),
    str_replace('42', '43', $log),
    str_replace('ff', 'ee', $log),
    str_replace('rc-catalog', 'other', $log),
    str_replace(
        'T Finalizing',
        'T SHA256 digest of uploaded artifact is ' . str_repeat('e', 64) . "\nT Finalizing",
        $log,
    ),
    str_replace('T Finalizing', "T Artifact other successfully finalized. Artifact ID 31\nT Finalizing", $log),
    str_replace('T Artifact download', "T Artifact download URL: https://example.org/other\nT Artifact download", $log),
    str_replace('T Finalizing', str_repeat("T gap\n", 6) . 'T Finalizing', $log),
] as $bad) {
    rcRefuse(fn() => rcVerifyUpload($receipt(), $bad));
}
$root = workspace('rc-artifacts');
$data = "$root/catalog-test";
$index = rcFixtureCatalog($data, $pins);
rcValidateCatalog($data, $pins);
$extra = "$data/catalog/packages/extra.zip";
touch($extra);
rcRefuse(fn() => rcValidateCatalog($data, $pins), 'Incorrect public release catalog');
unlink($extra);
$archive = "$data/catalog/packages/dev-client-{$pins->{'dev-client'}}.zip";
file_put_contents($archive, 'changed');
rcRefuse(fn() => rcValidateCatalog($data, $pins), 'Different package');
unset($index['packages']['surfacephp/dev-client']);
writeJson("$data/catalog/catalog.json", $index);
rcRefuse(fn() => rcValidateCatalog($data, $pins), 'Incorrect public release catalog');
foreach (['.', '../file', '/x', 'x//y', 'x/./y', '.git/info', 'd\\test', 'a:b', "foo\0", 'file. ', 'a//'] as $path) {
    rcRefuse(fn() => rcPath($path), 'Invalid artifact path');
}
$zip = "$root/test.zip";
rcFixtureZip($zip, ['link' => '..'], 0120777);
rcRefuse(fn() => rcUnpack($zip, "$root/unzip", null, new RcStream()), 'Non-regular ZIP');
mkdir("$root/catalog");
symlink('..', "$root/catalog/link");
run(['tar', '-cf', 'bad.tar', 'catalog/link'], $root);
rcFixtureZip($zip, ['catalog.tar' => file_get_contents("$root/bad.tar")]);
rcRefuse(fn() => rcUnpack($zip, "$root/untar", 'catalog.tar', new RcStream()), 'Non-regular tar');
file_put_contents("$root/catalog/example", 'ok');
chmod("$root/catalog/example", 04755);
run(['tar', '-cf', 'good.tar', 'catalog/example'], $root);
rcFixtureZip($zip, ['catalog.tar' => file_get_contents("$root/good.tar")]);
$item->size_in_bytes = filesize($zip);
rcRefuse(fn() => rcExtract($zip, $root, $receipt()), 'GitHub artifact size or SHA-256 differs');
$item->digest = 'sha256:' . hash_file('sha256', $zip);
$proof = $receipt();
$proof->job->logSha256 = str_repeat('d', 64);
$folder = rcExtract($zip, $root, $proof);
$path = "$root/receipt.json";
writeJson($path, $proof);
$hash = hash_file('sha256', $path);
$verify = fn($tree = null, $run = null) => rcVerifyArtifact($root, 'rc-catalog', $source->sha, $hash, $tree, $run);
ensure($verify($source->tree, 42) == $proof, 'Receipt changed');
rcRefuse(fn() => integrationVerifyArtifact($root, 'rc-catalog', $source->sha, $hash, $source->tree, 42));
$testProof->files = $proof->files;
$testProof->job->logSha256 = $proof->job->logSha256;
writeJson($path, $testProof);
$testHash = hash_file('sha256', $path);
rcRefuse(fn() => rcVerifyArtifact($root, 'rc-catalog', $source->sha, $testHash, $source->tree, 42), 'exact RC branch');
if ($pins->sdk === $base->sdk) {
    ensure(
        integrationVerifyArtifact($root, 'rc-catalog', $source->sha, $testHash, $source->tree, 42) == $testProof,
        'Integration receipt changed',
    );
}
writeJson($path, $proof);
rcRefuse(fn() => $verify(run: 16), 'Wrong artifact receipt');
rcRefuse(fn() => $verify(str_repeat('c', 40)), 'Wrong artifact receipt');
writeJson($path, rcChange($proof, ['run' => 16]));
rcRefuse($verify, 'Different artifact receipt');
writeJson($path, $proof);
$file = "$folder/catalog/example";
ensure(file_get_contents($file) === 'ok' && (fileperms($file) & 07777) === 0755, 'Unexpected content or special bits');
file_put_contents($file, 'no');
rcRefuse($verify, 'Artifact changed after download');
echo "PASS: RC pins, repository, job, artifact origin, upload log, catalog, archive paths and download integrity\n";
