<?php

declare(strict_types=1);

require __DIR__ . '/process.php';

function inspectRuntime(string $sdk): array
{
    $root = dirname(realpath($sdk));
    $env = ['LC_ALL' => 'C', 'PATH' => getenv('PATH'), 'LD_LIBRARY_PATH' => "$root/lib"];
    $items = [];
    foreach ([
        'surface.bin',
        'surface-core.bin',
        'surface-native.bin',
        'surface-web.bin',
        'php.bin',
        'lib/libphp.so',
        'surface-watch',
    ] as $name) {
        $path = "$root/$name";
        if ($name === 'surface-watch' && !file_exists($path)) {
            continue;
        }
        ensure(
            is_file($path) && !is_link($path) && ($name === 'lib/libphp.so' || is_executable($path)),
            "Invalid runtime: $name",
        );
        $sections = output(['readelf', '-SW', $path], env: $env);
        $dynamic = output(['readelf', '-dW', $path], env: $env);
        $versions = output(['readelf', '-VW', $path], env: $env);
        $deps = output(['ldd', $path], env: $env);
        ensure(!str_contains($deps, 'not found'), "Unresolved dependencies in $name");
        preg_match_all('/\bName: GLIBC_(\d+)\.(\d+)/', $versions, $matches, PREG_SET_ORDER);
        $items[$name] = [
            'bytes' => filesize($path),
            'sha256' => hash_file('sha256', $path),
            'glibc' => max(array_map(fn($m) => [(int) $m[1], (int) $m[2]], $matches)),
            'relr' => str_contains($dynamic, '(RELR)') && str_contains($sections, '.relr.dyn'),
            'relrAbi' => str_contains($versions, 'GLIBC_ABI_DT_RELR'),
            'stripped' => !str_contains($sections, '.symtab') && !str_contains($sections, '.debug_info'),
            'embed' => (bool) preg_match('/^\s*libphp\.so/m', $deps),
        ];
    }
    return $items;
}

$args = options(['previous', 'output'], ['require-relr']);
$current = inspectRuntime($args[0]);
ensure(isset($current['surface-watch']), 'Missing watcher');
foreach ($current as $name => $item) {
    ensure($item['stripped'] && $item['relr'] === $item['relrAbi'], "Unstripped or inconsistent RELR tags: $name");
    if (isset($args['require-relr']) && preg_match('/^surface.*\.bin$/D', $name)) {
        ensure($item['relr'], "Missing RELR: $name");
    }
}
$webCliOnly = !$current['surface-web.bin']['embed'] && !$current['php.bin']['embed'];
ensure(is_file(dirname(realpath($args[0])) . '/web-cli-only') === $webCliOnly, 'Unsafe Web export marker');
$result = compact('current', 'webCliOnly');
if (isset($args['previous'])) {
    $previous = $result['previous'] = inspectRuntime($args['previous']);
    $baseline = max(array_column($previous, 'glibc'));
    ensure(max(array_column($current, 'glibc')) <= $baseline, 'Higher glibc requirement');
    ensure(
        !in_array(true, array_column($current, 'relr'), true) || $baseline >= [2, 36],
        'RELR would raise minimum glibc',
    );
    foreach (array_intersect_key($previous, $current) as $name => $item) {
        echo "$name {$item['bytes']} -> {$current[$name]['bytes']}\n";
    }
}
if (isset($args['output'])) {
    testReport($args['output'], $result);
}
echo "Verified ELF dependencies, stripping, packed relocations and Web marker\n";
