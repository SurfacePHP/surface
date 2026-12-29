<?php

declare(strict_types=1);

use Surface\FuzzySearch\FuzzySearch;

if (!class_exists(FuzzySearch::class)) {
    require dirname(__DIR__) . '/src/FuzzySearch.php';
}

$check = static function (bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected fuzzy-search result');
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

$result = FuzzySearch::search('мс', ['Москва', 'Минск', 'Омск'], 2);
$check(count($result) === 2 && $result[0]['positions'] === [0, 2] && $result[0]['key'] === 0);
$check(FuzzySearch::match('zz', 'abc') === null && FuzzySearch::match('/', 'a/b')['positions'] === [1]);
$reject(fn() => FuzzySearch::search('', [], 0));
$reject(fn() => FuzzySearch::match("\xff", 'a'));
return true;
