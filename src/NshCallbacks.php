<?php

declare(strict_types=1);

namespace Surface;

use Closure;
use InvalidArgumentException;

/** @internal Own pending NSH service calls and reusable native callback handles. */
final class NshCallbacks
{
    /** @var list<array{id: string, method: string, arguments: list<array|\stdClass|string|int|float|bool|null>}> */
    private static array $nshCalls = [];
    /** @var array<string, ?Closure> */
    private static array $nshCallbacks = [];
    /** @var array<string, Closure> */
    private static array $nativeCallbacks = [];
    private static bool $nativeCallbackDirty = false;

    /**
     * @internal
     * @return array{'$nshCallback': string}
     */
    public static function register(Closure $callback): array
    {
        $id = bin2hex(random_bytes(16));
        self::$nativeCallbacks[$id] = $callback;
        return ['$nshCallback' => $id];
    }

    /**
     * @internal
     * @param array<string, array|\stdClass|string|int|float|bool|null> $handle
     */
    public static function release(array $handle): void
    {
        if (!is_string($handle['$nshCallback'] ?? null)) {
            throw new InvalidArgumentException('Invalid NSH callback handle.');
        }
        unset(self::$nativeCallbacks[$handle['$nshCallback']]);
    }

    /**
     * @internal Queue a native NSH service call for the UI engine thread.
     * @param list<array|\stdClass|string|int|float|bool|null> $arguments
     */
    public static function queue(string $method, array $arguments, ?Closure $then): string
    {
        $id = bin2hex(random_bytes(16));
        self::$nshCalls[] = ['id' => $id, 'method' => $method, 'arguments' => $arguments];
        self::$nshCallbacks[$id] = $then;
        return $id;
    }

    /** @return list<array{id: string, method: string, arguments: list<array|\stdClass|string|int|float|bool|null>}> */
    public static function calls(): array
    {
        return self::$nshCalls;
    }

    public static function commitSnapshot(): void
    {
        self::$nshCalls = [];
        self::$nativeCallbackDirty = false;
    }

    public static function hasUpdates(): bool
    {
        return self::$nshCalls !== [] || self::$nativeCallbackDirty;
    }

    /** Reusable handles may run outside normal snapshot dispatch. */
    public static function hasHandles(): bool
    {
        return self::$nativeCallbacks !== [];
    }

    /** @return array<string, array|\stdClass|string|int|float|bool|null> */
    public static function invoke(string $id, array|\stdClass|string|int|float|bool|null $value): array
    {
        $callback = self::$nativeCallbacks[$id] ?? throw new InvalidArgumentException(
            'Unknown or released NSH callback.',
        );
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Invalid NSH callback arguments.');
        }
        self::$nativeCallbackDirty = true;
        return [
            'id' => 'callback',
            'type' => 'view',
            'props' => (object) ['value' => Json::value($callback(...$value))],
            'children' => [],
        ];
    }

    public static function complete(array|\stdClass|string|int|float|bool|null $result): void
    {
        if (
            !is_array($result)
            || !is_string($result['id'] ?? null)
            || !is_bool($result['ok'] ?? null)
            || !$result['ok'] && !is_string($result['error'] ?? null)
        ) {
            throw new InvalidArgumentException('Invalid NSH service result.');
        }
        if (!array_key_exists($result['id'], self::$nshCallbacks)) {
            throw new InvalidArgumentException("Unknown or already completed NSH service request '{$result['id']}'.");
        }
        $callback = self::$nshCallbacks[$result['id']];
        unset(self::$nshCallbacks[$result['id']]);
        $error = !$result['ok'] && is_string($result['error'] ?? null) ? $result['error'] : null;
        if ($callback !== null) {
            $callback(Json::value($result['value'] ?? null), $error);
        } elseif ($error !== null) {
            throw new \RuntimeException("NSH service call failed: {$error}");
        }
    }
}
