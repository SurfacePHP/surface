<?php

declare(strict_types=1);

use Surface\TreeView\TreeView;

if (!class_exists(TreeView::class)) {
    require dirname(__DIR__) . '/src/TreeView.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected tree-view result');
    }
};
$reject = static function (callable $call, string $expected = InvalidArgumentException::class): void {
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $expected) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $expected");
};

$tree = new TreeView([['id' => 'root'], ['id' => 'note', 'parent' => 'root']]);
$result = $tree->visible(['root']);
$check(count($tree->visible()) === 1 && array_column($result, 'depth') === [0, 1]);
$check(array_column($result, 'branch') === [true, false]);
$reject(fn() => new TreeView([['id' => 'x', 'parent' => 'x']]));
$reject(fn() => new TreeView([['id' => 'x', 'parent' => 'y']]));
return true;
