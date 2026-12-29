<?php

declare(strict_types=1);

namespace Surface\Cache;

use Closure;
use InvalidArgumentException;
use LengthException;
use Surface\Storage;
use UnexpectedValueException;

/** Small binary values in one atomically replaced file per application. */
final readonly class Cache
{
    private Storage $storage;
    private string $path;
    private Closure $clock;

    /** @param (callable(): int)|null $clock Unix time in seconds. */
    public function __construct(string $appId, private int $quotaBytes = 1_048_576, ?callable $clock = null)
    {
        if ($quotaBytes < 1) {
            throw new InvalidArgumentException('Cache quota must be positive.');
        }
        $this->storage = new Storage($appId);
        $this->path = 'cache/' . hash('sha256', $appId) . '.json';
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $id = self::id($key);
        return $this->entries($this->now())[$id][1] ?? $default;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function set(string $key, string $value, ?int $ttl = null): void
    {
        $id = self::id($key);
        $now = $this->now();
        if ($ttl !== null && ($ttl < 1 || $ttl > PHP_INT_MAX - $now)) {
            throw new InvalidArgumentException('TTL must be positive and fit in a Unix timestamp.');
        }
        if (strlen($value) > $this->quotaBytes) {
            throw new LengthException('Value exceeds the cache quota.');
        }

        $entries = $this->entries($now);
        unset($entries[$id]); // Replacing a key moves it to the end of the eviction queue.
        $entries[$id] = [$ttl === null ? null : $now + $ttl, $value];
        $this->save($entries, evict: true);
    }

    public function remove(string $key): bool
    {
        $id = self::id($key);
        $entries = $this->entries($this->now());
        if (!isset($entries[$id])) {
            return false;
        }
        unset($entries[$id]);
        $this->save($entries, evict: false);
        return true;
    }

    /** Delete this application's file, even if it is corrupt. */
    public function clear(): bool
    {
        return $this->storage->delete($this->path);
    }

    private static function id(string $key): string
    {
        if (trim($key) === '' || strlen($key) > 256 || preg_match('/[\x00-\x1f\x7f]/', $key)
            || !preg_match('//u', $key)) {
            throw new InvalidArgumentException('Use a nonblank UTF-8 key of up to 256 bytes without control characters.');
        }
        return hash('sha256', $key);
    }

    private function now(): int
    {
        $now = ($this->clock)();
        if (!is_int($now) || $now < 0) {
            throw new UnexpectedValueException('The clock must return nonnegative integer Unix seconds.');
        }
        return $now;
    }

    /** @return array<string, array{?int, string}> Live entries in write order. */
    private function entries(int $now): array
    {
        if (!$this->storage->exists($this->path)) {
            return [];
        }
        $rows = json_decode($this->storage->read($this->path), false, 4, JSON_THROW_ON_ERROR);
        if (!is_array($rows)) {
            throw new UnexpectedValueException('Invalid cache file.');
        }
        $entries = [];
        foreach ($rows as $row) {
            if (!is_array($row) || count($row) !== 3) {
                throw new UnexpectedValueException('Invalid cache entry.');
            }
            [$id, $expires, $encoded] = $row;
            if (!is_string($id) || !preg_match('/\A[a-f0-9]{64}\z/', $id) || isset($entries[$id])
                || ($expires !== null && (!is_int($expires) || $expires < 1)) || !is_string($encoded)) {
                throw new UnexpectedValueException('Invalid cache metadata.');
            }
            $value = base64_decode($encoded, true);
            if ($value === false || base64_encode($value) !== $encoded) {
                throw new UnexpectedValueException('Invalid cache value.');
            }
            $entries[$id] = [$expires, $value];
        }
        return array_filter($entries, static fn(array $entry) => $entry[0] === null || $entry[0] > $now);
    }

    /** @param array<string, array{?int, string}> $entries */
    private function save(array $entries, bool $evict): void
    {
        if (!$entries) {
            $this->clear();
            return;
        }

        // Two brackets and N-1 commas cost N+1 bytes. Encode each row only once.
        $bytes = 1;
        $rows = [];
        foreach ($entries as $id => [$expires, $value]) {
            $row = json_encode([$id, $expires, base64_encode($value)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $rows[] = $row;
            $bytes += strlen($row) + 1;
        }
        foreach ($rows as $index => $row) {
            if (!$evict || $bytes <= $this->quotaBytes) {
                break;
            }
            unset($rows[$index]);
            $bytes -= strlen($row) + 1;
        }
        if (!$rows) {
            throw new LengthException('Encoded entry exceeds the cache quota.');
        }
        $this->storage->write($this->path, '[' . implode(',', $rows) . ']');
    }
}
