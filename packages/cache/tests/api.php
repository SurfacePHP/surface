<?php

declare(strict_types=1);

use Surface\Cache\Cache;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Cache.php';

function rejects(string $type, Closure $operation): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $type");
}

$root = workspace('cache');
ensure(putenv("SURFACE_DATA_DIR=$root"), 'Missing test storage');
$now = 1_700_000_000;
$clock = static function () use (&$now): int {
    return $now;
};
$one = new Cache('demo', clock: $clock);
$two = new Cache('Demo', clock: $clock);
$path = "$root/cache/" . hash('sha256', 'demo') . '.json';
$key = '../outside';
file_put_contents("$root/outside", 'untouched');
ensure(!$one->has($key) && $one->get($key, 'miss') === 'miss', 'Incorrect miss');
$one->set($key, "\0\xff", ttl: 5);
$one->set('ключ', '');
ensure(is_file($path) && file_get_contents("$root/outside") === 'untouched', 'Unsafe storage path');
ensure(!$two->has($key) && !$one->has('../Outside'), 'Application or key collision');
$two->set($key, 'separate');
$now += 4;
$reopened = new Cache('demo', clock: $clock);
ensure($reopened->get($key) === "\0\xff", 'Failed to reopen binary data');
++$now;
ensure($reopened->get($key) === null && !$one->has($key) && !$one->remove($key), 'TTL boundary');
ensure($one->has('ключ') && $one->get('ключ', 'miss') === '', 'Lost an empty value');
$one->set($key, 'new');
ensure($one->remove('ключ') && !$one->remove('ключ') && $one->get($key) === 'new', 'Removal status');
ensure($one->clear() && !$one->clear() && !$one->has($key), 'Clear status');
ensure($two->get($key) === 'separate' && file_get_contents("$root/outside") === 'untouched', 'Clear leaked');

// Two short records fit; a third must evict the oldest live write.
$cache = new Cache('demo', quotaBytes: 180, clock: $clock);
$cache->set('a', 'A');
$cache->set('b', 'B', ttl: 1);
++$now;
$cache->set('c', 'C');
ensure($cache->get('a') === 'A' && !$cache->has('b') && $cache->has('c'), 'Expired entry displaced live data');
$cache->set('d', 'D');
ensure(!$cache->has('a') && $cache->has('c') && $cache->has('d'), 'Read changed eviction order');
$cache->set('c', 'CC');
$cache->set('e', 'E');
ensure(!$cache->has('d') && $cache->get('c') === 'CC' && $cache->get('e') === 'E', 'Replacement order');
ensure(strlen(file_get_contents($path)) <= 180, 'Cache file exceeded quota');

foreach (['', ' ', "bad\0key", "\xff", str_repeat('x', 257)] as $invalid) {
    rejects(InvalidArgumentException::class, fn() => $cache->set($invalid, 'bad'));
    rejects(InvalidArgumentException::class, fn() => $cache->get($invalid));
    rejects(InvalidArgumentException::class, fn() => $cache->remove($invalid));
}
foreach ([0, -1, PHP_INT_MAX] as $ttl) {
    rejects(InvalidArgumentException::class, fn() => $cache->set('c', 'bad', $ttl));
}
rejects(InvalidArgumentException::class, fn() => new Cache('../demo'));
rejects(InvalidArgumentException::class, fn() => new Cache('demo', 0));
rejects(UnexpectedValueException::class, fn() => (new Cache('demo', clock: fn() => -1))->get('c'));
foreach ([100, 181] as $size) {
    rejects(LengthException::class, fn() => $cache->set('c', str_repeat('x', $size)));
}
ensure($cache->get('c') === 'CC' && $cache->get('e') === 'E', 'Rejected write mutated cache');

ensure($cache->remove('c'), 'Expected a live entry');
$size = strlen(file_get_contents($path));
(new Cache('demo', $size, $clock))->set('e', 'E');
rejects(LengthException::class, fn() => (new Cache('demo', $size - 1, $clock))->set('e', 'E'));
ensure($cache->get('e') === 'E' && $cache->remove('e') && !is_file($path), 'Exact quota or last removal');

file_put_contents($path, '{');
rejects(JsonException::class, fn() => $cache->get('a', 'miss'));
$id = hash('sha256', 'a');
foreach ([
    [['../bad', null, '']],
    [[$id, 'tomorrow', '']],
    [[$id, null, '!']],
    [[$id, null, ''], [$id, null, '']],
] as $rows) {
    $json = json_encode($rows, JSON_THROW_ON_ERROR);
    file_put_contents($path, $json);
    rejects(UnexpectedValueException::class, fn() => $cache->set('a', 'bad'));
    ensure(file_get_contents($path) === $json, 'Overwrote corrupt data');
}
ensure($cache->clear(), 'Could not discard corrupt cache');

if (PHP_OS_FAMILY !== 'Windows') {
    ensure(symlink("$root/outside", $path), 'Could not create test symlink');
    rejects(RuntimeException::class, fn() => $cache->get('a'));
    rejects(RuntimeException::class, fn() => $cache->set('a', 'bad'));
    rejects(RuntimeException::class, fn() => $cache->clear());
    ensure(is_link($path) && file_get_contents("$root/outside") === 'untouched', 'Followed storage symlink');
}
echo "Cache: persistence, TTL, isolation, quota, eviction, deletion, invalid input and corruption passed\n";
