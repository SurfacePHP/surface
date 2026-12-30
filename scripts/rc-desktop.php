<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-evidence.php';
require_once __DIR__ . '/desktop-operations.php';

// Recompute the package inventory from the release ZIPs. Do not load PHP or
// trust lists of installed files supplied by the desktop application.
function operationsInventory(string $catalog, string $name, string $digest): array
{
    $budget = new RcStream();
    ensure($budget->digest("$catalog/catalog.json") === $digest && count(OPS_PACKAGES) === 16,
        'Unexpected desktop catalog');
    $entries = readJson("$catalog/catalog.json")->packages;
    $versions = readJson(ROOT . '/scripts/component-versions.json')->plugins;
    $result = [];
    foreach (operationsSelection($name) as $slug) {
        $item = $entries->{"surfacephp/$slug"};
        $path = "$catalog/packages/$slug-$item->version.zip";
        ensure($versions->$slug === $item->version && $budget->digest($path) === $item->sha256,
            "Different package: $slug");
        $zip = apkFile($path);
        $installed = $api = 0;
        try {
            foreach (rcZipMembers($zip, true) as $file => [$index]) {
                rcZipDigest($zip, $index, $budget);
                ++$installed;
                if (str_starts_with($file, 'src/') && str_ends_with($file, '.php')) {
                    ++$api;
                }
            }
        } finally {
            $zip->close();
        }
        ensure($api > 0, "No PHP API: $slug");
        $result[$slug] = ['version' => $item->version, 'zip' => $item->sha256, 'installed' => $installed, 'api' => $api];
    }
    return $result;
}

function operationsObservations(string $target, object $input, object $report, array $inventory): array
{
    $name = $input->name;
    $expected = operationsSelection($name);
    $windows = $target === 'windows-x64';
    ensure($report->target === $target && rcHash($report->binary) && $report->sdk === $input->sdk
        && $report->catalog === $input->catalog && rcHash($input->sdk) && rcHash($input->catalog)
        && in_array($report->fixture, rcSourceHashes(ROOT . "/tests/runtime/desktop-$name/app.php", $windows), true)
        && in_array($report->validator, rcSourceHashes(__DIR__ . '/desktop-operations.php', $windows), true)
        && in_array($report->exporter, rcSourceHashes(ROOT . '/tests/desktop-export.ps1', $windows), true)
        && array_keys((array) $report->packages) === $expected && array_keys($inventory) === $expected,
        'Incomplete desktop export or different fixture');
    $metadata = ['id' => "dev.surfacephp.test.$name", 'name' => 'Exported Probe',
        'version' => '1.2.3', 'build' => 42, 'development' => true];
    ensure((array) $report->metadata === $metadata, 'Wrong staged metadata');
    foreach ($inventory as $slug => $item) {
        $entry = $report->packages->$slug;
        ensure($entry->version === $item['version'] && $entry->zip === $item['zip'] && $entry->installed === $item['installed']
            && is_int($entry->exported) && $entry->exported >= $item['api'] && $entry->exported <= $item['installed'],
            "Unexpected $target package: $slug");
    }
    ensure(is_array($report->launches) && array_keys($report->launches) === [0, 1], 'Expected two desktop launches');
    $counts = $markers = $components = $requests = [];
    foreach ($report->launches as $index => $launch) {
        $pass = $index + 1;
        if ($name === 'components') {
            ensure($launch->pass === $pass && $launch->exit === 0 && $launch->events === [], 'Wrong component launch');
            $components[] = rcComponents($launch->components, explode('-', $target)[0], $pass);
            $ids = array_values((array) $launch->components->requests);
            ensure(!array_intersect($requests, $ids), 'Reused component request across launches');
            $requests = $ids;
            continue;
        }
        if ($name === 'info') {
            ensure($launch->pass === $pass && $launch->exit === 0 && $launch->events === []
                && $launch->storage === ($index === 0 ? 'created' : 'restored and removed')
                && is_object($launch->current) && (array) $launch->current->info === $metadata
                && $launch->current->display === $metadata['name'] && $launch->current->label === '1.2.3 (42)',
                'Different packaged AppInfo or profile persistence');
            continue;
        }
        ensure($launch->pass === $pass && $launch->exit === 0 && is_array($launch->events)
            && array_is_list($launch->events) && count($launch->events) === 56 - $index, 'Wrong launch or incomplete observations');
        $markers[] = operationsEvents($target, $pass, $launch->events);
        $order = array_column($launch->events, 0);
        foreach (['editor', 'rich', 'terminal', 'speech', 'photos', 'picker', 'push', 'thread'] as $key) {
            ensure(array_search($key, $order, true) < array_search("done-$key", $order, true), "Premature completion: $key");
        }
        $counts[] = count($order);
    }
    if ($name === 'components') {
        return ['target' => $target, 'components' => $components, 'launches' => 2];
    }
    if ($name === 'info') {
        return ['target' => $target, 'metadata' => $metadata, 'launches' => 2, 'storage' => 'created, recovered, removed'];
    }
    ensure($markers[0] !== $markers[1], 'Clipboard marker reused');
    return ['target' => $target, 'sdk' => $input->sdk, 'catalog' => $input->catalog, 'packages' => count($inventory),
        'observations' => $counts, 'backgroundTask' => 391, 'installedBuild' => 42];
}

function rejectOperationsChanges(string $target, object $input, object $report, array $inventory): int
{
    $changes = [
        static fn($i, $r) => $i->sdk = str_repeat('0', 64),
        static fn($i, $r) => $i->catalog = str_repeat('0', 64),
        static fn($i, $r) => $r->fixture = $r->validator,
        static fn($i, $r) => $r->validator = $r->fixture,
        static fn($i, $r) => $r->target = 'linux-x64',
        static fn($i, $r) => $r->binary = '',
        static fn($i, $r) => $r->packages->device->installed++,
        static fn($i, $r) => $r->packages->editor->exported = 0,
        static fn($i, $r) => $r->packages->camera->version = '0.0.0',
        static fn($i, $r) => array_pop($r->launches),
        static fn($i, $r) => $r->launches[1] = $r->launches[0],
        static fn($i, $r) => $r->launches[1]->exit = 1,
        static fn($i, $r) => array_pop($r->launches[0]->events),
        static fn($i, $r) => $r->launches[0]->events[0] = $r->launches[0]->events[1],
    ];
    foreach (OPS_PACKAGES as $slug) {
        $changes[] = static fn($i, $r) => $r->packages->$slug->zip = str_repeat('0', 64);
    }
    foreach ($report->launches as $index => $launch) {
        foreach ($launch->events as $n => $_) {
            $changes[] = static fn($i, $r) => $r->launches[$index]->events[$n][1] = false;
        }
    }
    $first = array_column($report->launches[0]->events, 2, 0);
    $second = array_column($report->launches[1]->events, 2, 0);
    $positions = array_flip(array_column($report->launches[1]->events, 0));
    foreach (['read' => $first['read'], 'restored' => [], 'due' => [391], 'update-42' => true, 'update-43' => false,
        'bio-2' => !$second['bio-1'], 'camera-2' => !$second['camera-1'], 'access-1' => null] as $key => $bad) {
        $changes[] = static fn($i, $r) => $r->launches[1]->events[$positions[$key]][2] = $bad;
    }
    foreach ([['schedule', 'cancel'], ['written', 'reset'], ['rich', 'done-rich']] as [$a, $b]) {
        $changes[] = static function ($i, $r) use ($positions, $a, $b) {
            $events = &$r->launches[1]->events;
            [$events[$positions[$a]], $events[$positions[$b]]] = [$events[$positions[$b]], $events[$positions[$a]]];
        };
    }
    foreach ($changes as $change) {
        [$i, $r] = json_decode(json_encode([$input, $report], JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $change($i, $r);
        try {
            operationsObservations($target, $i, $r, $inventory);
        } catch (RuntimeException) {
            continue;
        }
        throw new LogicException("Accepted a changed $target desktop report");
    }
    return count($changes);
}

function rejectInfoChanges(string $target, object $input, object $report, array $inventory): int
{
    $changes = [
        static fn($r) => $r->sdk = '',
        static fn($r) => $r->exporter = '',
        static fn($r) => $r->packages->{'app-info'}->exported = 0,
        static fn($r) => $r->metadata->development = false,
        static fn($r) => $r->launches[0]->current = null,
        static fn($r) => $r->launches[0]->current->display = 'Wrong',
        static fn($r) => $r->launches[1]->current->label = 'Wrong',
        static fn($r) => $r->launches[1]->storage = 'created',
        static fn($r) => $r->launches[1]->exit = 1,
        static fn($r) => array_pop($r->launches),
    ];
    foreach (['id', 'name', 'version', 'build', 'development'] as $field) {
        foreach ([0, 1] as $n) {
            $changes[] = static fn($r) => $r->launches[$n]->current->info->$field = null;
        }
    }
    foreach ($changes as $change) {
        $copy = json_decode(json_encode($report, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $change($copy);
        try {
            operationsObservations($target, $input, $copy, $inventory);
        } catch (RuntimeException) {
            continue;
        }
        throw new LogicException("Accepted changed $target application metadata");
    }
    return count($changes);
}

function rejectComponentChanges(string $target, object $input, object $report, array $inventory): int
{
    $changes = [
        static fn($r) => $r->launches[1]->components->requests = $r->launches[0]->components->requests,
        static fn($r) => $r->launches[1]->components->requests->after = $r->launches[1]->components->requests->before,
        static fn($r) => $r->launches[0]->components->native->after = 'Before',
        static fn($r) => $r->launches[1]->components->native->rich = 'Rich 1',
        static fn($r) => $r->launches[0]->components->native->editor = 'Original',
        static fn($r) => $r->launches[1]->components->native->empty = 'Before',
        static fn($r) => $r->launches[0]->components->native->os = 'other',
        static fn($r) => array_pop($r->launches[0]->components->dispatch),
        static fn($r) => array_pop($r->launches[1]->components->rejected),
        static fn($r) => $r->launches[1]->components->dispatch[4][1]->emoji = 'wrong',
        static fn($r) => $r->launches[1]->exit = 1,
    ];
    foreach (COMPONENT_PACKAGES as $slug) {
        $changes[] = static fn($r) => $r->packages->$slug->zip = '';
    }
    foreach ($report->launches[0]->components->root->children as $n => $_) {
        $changes[] = static fn($r) => $r->launches[0]->components->root->children[$n]->props->attributes = null;
    }
    foreach ($changes as $change) {
        $copy = json_decode(json_encode($report, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        $change($copy);
        try {
            operationsObservations($target, $input, $copy, $inventory);
        } catch (RuntimeException) {
            continue;
        }
        throw new LogicException("Accepted changed $target component report");
    }
    return count($changes);
}

function rcDesktopExports(string $folder, string $target, string $sdk, string $catalog): array
{
    $results = [];
    foreach ($target === 'linux-x64' ? ['info', 'components'] : ['info', 'operations', 'components'] as $name) {
        $file = "$folder/desktop-$name.json";
        $report = readJson($file);
        $input = (object) compact('sdk', 'catalog', 'name');
        $inventory = operationsInventory("$folder/release/catalog", $name, $catalog);
        $checked = operationsObservations($target, $input, $report, $inventory);
        [$reject, $total] = match ($name) {
            'info' => [rejectInfoChanges(...), 20],
            'components' => [rejectComponentChanges(...), 29],
            'operations' => [rejectOperationsChanges(...), 152],
        };
        $rejected = $reject($target, $input, $report, $inventory);
        ensure($rejected === $total, 'Incomplete desktop rejection tests');
        $results[$name] = $checked + ['rejected' => $rejected, 'sha256' => hash_file('sha256', $file)];
    }
    return $results;
}

if (realpath($argv[0]) === __FILE__) {
    $target = match (PHP_OS_FAMILY) {
        'Windows' => 'windows-x64', 'Darwin' => 'macos-arm64', 'Linux' => 'linux-x64',
    };
    $folder = $argv[1];
    $release = readJson("$folder/release/release-index.json")->releases[0];
    $sdk = $release->artifacts->$target->sha256;
    $catalog = hash_file('sha256', "$folder/release/catalog/catalog.json");
    $proof = rcDesktopExports($folder, $target, $sdk, $catalog);
    echo 'PASS desktop exports: ', json_encode($proof, JSON_THROW_ON_ERROR), "\n";
}
