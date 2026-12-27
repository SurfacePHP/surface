<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';

final class AppleProbeBlocked extends RuntimeException {}

function appleSource(string $path): string
{
    if (!is_file($path)) {
        throw new AppleProbeBlocked("Missing local input: $path");
    }
    return hash_file('sha256', $path);
}

function applePackage(string $catalog, string $slug, object $entry, string $target): void
{
    ensure(
        preg_match('/^[a-z][a-z0-9-]+$/D', $slug)
        && preg_match('/^\d+\.\d+\.\d+(?:-(?:beta|rc)\.[1-9]\d*)?$/D', $entry->version),
        "Invalid package or version: $slug",
    );
    $file = "$catalog/packages/$slug-$entry->version.zip";
    ensure(realpath($file) === $file && appleSource($file) === $entry->sha256, "Unexpected package archive: $slug");
    $zip = new ZipArchive();
    ensure($zip->open($file, ZipArchive::RDONLY) === true, "Cannot read $slug");
    try {
        $manifest = json_decode($zip->getFromName('composer.json'), flags: JSON_THROW_ON_ERROR);
        ensure(
            $manifest->name === "surfacephp/$slug" && $manifest->version === $entry->version,
            "Mismatched package: $slug",
        );
        $size = 0;
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $item = $zip->statIndex($i);
            $name = $item['name'];
            ensure(!isset($seen[$name]), "Duplicate entry: $slug/$name");
            $seen[$name] = true;
            if (!str_starts_with($name, 'native/')) {
                continue;
            }
            $size += $item['size'];
            ensure(
                $size <= (32 * 1024 * 1024)
                && !strpbrk($name, "\\:\0")
                && !array_intersect(explode('/', $name), ['', '.', '..'])
                && $zip->getExternalAttributesIndex($i, $os, $attrs)
                && (($attrs >> 16) & 0170000) === 0100000,
                "Unexpected native source entry: $slug/$name",
            );
            $path = "$target/$slug/$name";
            directory(dirname($path));
            $dest = fopen($path, 'xb');
            $source = $zip->getStreamIndex($i);
            try {
                ensure(stream_copy_to_stream($source, $dest) === $item['size'], "Truncated source: $name");
            } finally {
                fclose($dest);
                fclose($source);
            }
        }
    } finally {
        $zip->close();
    }
}

function applePlugins(?string $plugins, array $names, array &$report, string $work): string
{
    if ($plugins !== null || !is_file(ROOT . '/versions.json')) {
        $path = realpath($plugins ?? ROOT . '/plugins');
        if (!$path || !is_dir($path)) {
            throw new AppleProbeBlocked('Missing local plugin directory');
        }
        $report['source'] = ['directory' => $path];
        return $path;
    }
    $versions = readJson(ROOT . '/versions.json');
    $catalog = realpath(ROOT . '/catalog');
    ensure(
        $catalog && hash_file('sha256', "$catalog/catalog.json") === $versions->catalogSha256,
        'Local catalog SHA-256 mismatch',
    );
    $index = readJson("$catalog/catalog.json");
    ensure($index->schema === 1 && $index->sdk === $versions->sdk, 'Wrong local catalog version');
    $report['source'] = ['catalog' => "$catalog/catalog.json", 'sha256' => $versions->catalogSha256, 'packages' => []];
    foreach ($names as $name) {
        $entry = $index->packages->{"surfacephp/$name"};
        ensure($entry->version === $versions->plugins->$name, "Wrong plugin version: $name");
        applePackage($catalog, $name, $entry, "$work/packages");
        $report['source']['packages'][$name] = ['version' => $entry->version, 'sha256' => $entry->sha256];
    }
    return "$work/packages";
}

function appleProbe(array $args, array $names, string $level, Closure $action): int
{
    umask(0077);
    $path = $args['report'] ?? null;
    ensure($path === null || !is_link($path) && !file_exists($path), 'Supply a new report');
    $report = [
        'host' => php_uname(),
        'argv' => $_SERVER['argv'],
        'commands' => [],
        'status' => 'NOT_RUN',
        'level' => isset($args['check-sources']) ? 'analysis' : $level,
    ];
    $work = temporary(realpath(sys_get_temp_dir()), 'Surface Apple inputs ');
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            pcntl_signal($signal, static fn() => throw new RuntimeException('Probe interrupted'));
        }
    }
    try {
        $plugins = applePlugins($args['plugins'] ?? null, $names, $report, $work);
        $action($plugins, $work, $report);
        $report['status'] = 'PASS';
        if (isset($args['check-sources'])) {
            echo count($names), " plugin source sets verified; runtime NOT_RUN\n";
        }
    } catch (Throwable $error) {
        $report['status'] = $error instanceof AppleProbeBlocked ? 'BLOCKED' : 'FAIL';
        $report['reason'] = $error->getMessage();
        fwrite(STDERR, "{$report['status']}: {$report['reason']}\n");
    } finally {
        removeTree($work);
        if ($path !== null) {
            testReport($path, $report);
        }
    }
    return (int) ($report['status'] !== 'PASS');
}
