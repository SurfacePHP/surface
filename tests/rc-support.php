<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';
require_once ROOT . '/scripts/rc-checks.php';

function rcRefuse(Closure $action, string $reason = ''): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        ensure(str_contains($error->getMessage(), $reason), 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException("Accepted invalid input: $reason");
}

function rcChange(object $item, array $changes): object
{
    return (object) ($changes + (array) $item);
}

function rcFixture(): array
{
    $pins = readJson(ROOT . '/scripts/component-versions.json');
    $branch = $pins->sdk === '1.0.0' ? 'release/1.0.0' : "ci/rc/$pins->sdk";
    $source = (object) ['sha' => str_repeat('a', 40), 'tree' => str_repeat('b', 40), 'branch' => $branch];
    $repo = (object) ['id' => RC_REPO_ID, 'full_name' => RC_REPO, 'private' => false];
    $run = (object) [
        'id' => 42,
        'head_repository' => clone $repo,
        'repository' => $repo,
        'event' => 'push',
        'head_sha' => $source->sha,
        'head_commit' => (object) ['id' => $source->sha, 'tree_id' => $source->tree],
        'path' => '.github/workflows/rc.yml',
        'workflow_id' => RC_WORKFLOW,
        'head_branch' => $source->branch,
        'run_attempt' => 2,
        'status' => 'completed',
        'conclusion' => 'success',
    ];
    return [$pins, $source, $run];
}

function rcFixtureJobs(object $source, bool $php = false): array
{
    $jobs = [];
    $policy = rcJobPolicy($php);
    if (!$php) {
        $policy += array_fill_keys(RC_OPTIONAL, [null, []]);
    }
    foreach ($policy as $name => [$runner, $checks]) {
        $jobs[$name] = (object) [
            'id' => count($jobs) + 1,
            'run_id' => 42,
            'name' => $name,
            'run_attempt' => 1,
            'head_sha' => $source->sha,
            'labels' => $runner === null ? [] : [$runner],
            'runner_group_id' => 0,
            'runner_group_name' => 'GitHub Actions',
            'status' => 'completed',
            'conclusion' => $runner ? 'success' : 'skipped',
            'started_at' => '2026-01-01T12:00:00Z',
            'completed_at' => '2026-01-01T12:01:00Z',
            'steps' => array_map(fn($step) => (object) [
                'name' => $step,
                'status' => 'completed',
                'conclusion' => 'success',
            ], $checks),
        ];
    }
    return $jobs;
}

function rcFixtureZip(string $path, array $items, int $mode = 0100644): void
{
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Cannot create test ZIP');
    foreach ($items as $name => $bytes) {
        ensure(
            $zip->addFromString($name, $bytes)
            && $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16),
            "Cannot write $name",
        );
    }
    ensure($zip->close(), 'Cannot close test ZIP');
    clearstatcache(true, $path);
}

function rcFixtureCatalog(string $data, object $pins): array
{
    $packages = [];
    directory("$data/catalog/packages");
    foreach ((array) $pins->plugins + ['dev-client' => $pins->{'dev-client'}] as $slug => $version) {
        $name = "surfacephp/$slug";
        $path = "$data/catalog/packages/$slug-$version.zip";
        rcFixtureZip($path, ['composer.json' => json_encode(compact('name', 'version'), JSON_THROW_ON_ERROR)]);
        $packages[$name] = ['version' => $version, 'sha256' => hash_file('sha256', $path), 'native' => new stdClass()];
    }
    $index = ['schema' => 1, 'sdk' => $pins->sdk, 'packages' => $packages];
    writeJson("$data/catalog/catalog.json", $index);
    return $index;
}
