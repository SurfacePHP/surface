<?php

declare(strict_types=1);

namespace Surface\Preferences;

use InvalidArgumentException;
use Surface\Storage;
use UnexpectedValueException;

/** One atomically replaced file per key, so independent writes cannot overwrite each other. */
final readonly class Preferences
{
    private Storage $storage;

    public function __construct(string $appId, private string $profile = 'default')
    {
        self::validate($profile);
        $this->storage = new Storage($appId);
    }

    private static function validate(string $name): void
    {
        if (trim($name) === '' || strlen($name) > 256 || preg_match('/[\x00-\x1f\x7f]/', $name)
            || !preg_match('//u', $name)) {
            throw new InvalidArgumentException('Use a nonblank UTF-8 name of up to 256 bytes without control characters.');
        }
    }

    private function path(string $key): string
    {
        self::validate($key);
        return 'preferences/' . hash('sha256', $this->profile . "\0" . $key) . '.json';
    }

    public function has(string $key): bool
    {
        return $this->storage->exists($this->path($key));
    }

    public function set(string $key, bool|int|float|string|array $value): void
    {
        $path = $this->path($key);
        if (is_array($value) && (!array_is_list($value) || !array_all($value, static fn($item) => is_string($item)))) {
            throw new InvalidArgumentException('Preferences accept only lists of strings as arrays.');
        }
        $this->storage->writeJson($path, $value);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $path = $this->path($key);
        if (!$this->storage->exists($path)) {
            return $default;
        }
        $value = json_decode($this->storage->read($path), false, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (is_scalar($value) && (!is_float($value) || is_finite($value))) {
            return $value;
        }
        if (is_array($value) && array_all($value, static fn($item) => is_string($item))) {
            return $value;
        }
        throw new UnexpectedValueException('Invalid stored preference.');
    }

    public function remove(string $key): bool
    {
        return $this->storage->delete($this->path($key));
    }
}
