<?php

declare(strict_types=1);

function exercisePortable(string $project): array
{
    $passed = [];
    foreach (require __DIR__ . '/portable.php' as $slug => $class) {
        $file = "$project/vendor/surfacephp/$slug/tests/api.php";
        if (!class_exists($class) || (static fn() => require $file)() !== true) {
            throw new RuntimeException("Installed PHP API failed: $slug");
        }
        $passed[] = $slug;
    }
    if (count($passed) !== 31) {
        throw new RuntimeException('Incomplete portable API run');
    }
    return $passed;
}

if (isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    require $argv[1] . '/vendor/autoload.php';
    echo 'Installed PHP API passed: ', implode(', ', exercisePortable($argv[1])), "\n";
}
