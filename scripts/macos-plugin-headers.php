<?php

declare(strict_types=1);

require __DIR__ . '/build.php';

$trees = $replace = $templates = $selected = $stale = [];
$ios = $shared = $write = false;
for ($i = 1; $i < $argc; ++$i) {
    match ($argv[$i]) {
        '--plugins' => $trees[] = $argv[++$i],
        '--replace' => $replace[] = $argv[++$i],
        '--write' => $write = true,
        '--ios' => $ios = true,
        '--shared' => $shared = true,
        default => throw new InvalidArgumentException("Unexpected option: $argv[$i]"),
    };
}
ensure(!$shared || !$ios, 'Select one Apple helper group');
if ($shared || $ios) {
    foreach ($shared ? ['apple-operation.h', 'apple-authorization.h'] : ['presentation.h', 'handoff.h'] as $name) {
        $templates[$name] = file_get_contents(ROOT . "/platform/apple/plugins/$name");
    }
    $pattern = $shared ? '*/native/*/*.m' : '*/native/apple-mobile/Plugin.m';
} else {
    $templates['requests.h'] = file_get_contents(ROOT . '/platform/macos/plugin-requests.h');
    $pattern = '*/native/macos/plugin.m';
}
foreach ($trees ?: [ROOT . '/plugins'] as $tree) {
    $root = realpath($tree);
    ensure($root !== false && !is_link($tree), "Unexpected tree: $tree");
    foreach (glob("$root/$pattern") as $file) {
        ensure(realpath($file) === $file, "Linked source: $file");
        $source = file_get_contents($file);
        foreach ($templates as $name => $template) {
            $include = $shared ? "../$name" : $name;
            if (!str_contains($source, "#include \"$include\"")) {
                continue;
            }
            $path = dirname($file, $shared ? 2 : 1) . "/$name";
            ensure(!is_link($path), "Linked target: $path");
            $selected[$name][basename(dirname($file, 3))] = true;
            $old = file_exists($path) ? file_get_contents($path) : null;
            if ($old !== $template) {
                ensure(!$write || $old === null || in_array(hash('sha256', $old), $replace, true), "Locally edited helper: $path");
                $stale[$path] = $template;
            }
        }
    }
}
ensure($selected !== [], 'No Apple helpers selected');
foreach ($stale as $path => $bytes) {
    echo $write ? 'Updating ' : 'Out of date: ', "$path\n";
    if ($write) {
        file_put_contents($path, $bytes);
    }
}
foreach ($selected as $name => $packages) {
    echo hash('sha256', $templates[$name]), " $name ", count($packages), ' packages: ', implode(', ', array_keys($packages)), "\n";
}
exit((int) ($stale && !$write));
