<?php

declare(strict_types=1);

use Surface\DataGrid\DataGrid;

if (!class_exists(DataGrid::class)) {
    require dirname(__DIR__) . '/src/DataGrid.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected data-grid result');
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

$rows = [['id' => 1], ['id' => 3], ['id' => 2]];
$result = DataGrid::page($rows, ['id' => 'desc'], size: 2);
$check($result === ['total' => 3, 'rows' => [['id' => 3], ['id' => 2]]]);
$check(DataGrid::page($rows, [], 2, 1, fn($r) => $r['id'] > 1)['rows'] === [['id' => 2]]);
$check(DataGrid::page([[], ...$rows], ['id' => 'desc'])['rows'][3] === []);
$reject(fn() => DataGrid::page([], page: 0));
$reject(fn() => DataGrid::page([], ['id' => 'wrong']));
return true;
