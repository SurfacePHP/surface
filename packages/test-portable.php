<?php

declare(strict_types=1);

require __DIR__ . '/../tests/support.php';

$packages = require __DIR__ . '/portable.php';
ensure(count($packages) === 31, 'Unexpected portable inventory');
$failed = [];
foreach ($packages as $slug => $class) {
    $root = __DIR__ . "/$slug";
    $examples = file_get_contents("$root/README.md");
    $api = file_get_contents("$root/tests/api.php");
    ensure(preg_match('~```php\R(.*?)\R```~s', $examples, $block) === 1, "Missing example: $slug");
    $program = str_replace("\r\n", "\n", $block[1]);
    $prefix = "<?php\n\nuse $class;\n\nrequire __DIR__ . '/vendor/autoload.php';\n\n";
    $suffix = "\nvar_dump(\$result);";
    ensure(str_starts_with($program, $prefix) && str_ends_with($program, $suffix)
        && str_contains(str_replace("\r\n", "\n", $api), substr($program, strlen($prefix), -strlen($suffix))),
        "README and tests differ for $slug");
    try {
        output([PHP_BINARY, '-d', 'error_reporting=-1', "$root/tests/api.php"]);
    } catch (RuntimeException $e) {
        $failed[] = $slug;
        continue;
    }
    echo "Portable API passed: $slug\n";
}
ensure(!$failed, 'Failed portable tests: ' . implode(', ', $failed));
