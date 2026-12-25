<?php

declare(strict_types=1);

namespace Surface;

use Closure;
use LogicException;
use RuntimeException;
use Throwable;

/** A pending platform operation; callbacks run on the PHP application thread. */
final class NativeRequest
{
    /** @var array<int, self> */
    private static array $pending = [];

    private bool $done = false;
    private array|\stdClass|string|int|float|bool|null $value = null;
    private ?Throwable $error = null;
    /** @var array<array-key, array|\stdClass|string|int|float|bool|null>|null */
    private ?array $preparation = null;
    private bool $remote = false;

    /** @var list<array{Closure, ?Closure}> */
    private array $callbacks = [];

    public function __construct(
        private readonly string $plugin,
        private string $id,
        private readonly string $operation = 'request',
    ) {}

    /**
     * @internal An operation awaiting the host's native library preparation.
     * @param array<array-key, array|\stdClass|string|int|float|bool|null> $payload
     */
    public static function preparing(string $plugin, string $operation, array $payload): self
    {
        $request = new self($plugin, '', $operation);
        $request->preparation = $payload;
        return $request;
    }

    /** @internal Convert a plugin result into an immediate or pending request. */
    public static function fromValue(
        string $plugin,
        string $operation,
        array|\stdClass|string|int|float|bool|null $value,
    ): self {
        if (is_array($value) && array_key_exists('request', $value)) {
            if (!is_string($value['request']) || $value['request'] === '') {
                throw new RuntimeException("Native plugin '{$plugin}' returned an invalid request handle.");
            }
            return new self($plugin, $value['request'], $operation);
        }
        return self::completed($plugin, $operation, $value);
    }

    /** @internal An operation that returned its result directly. */
    public static function completed(
        string $plugin,
        string $operation,
        array|\stdClass|string|int|float|bool|null $value,
    ): self {
        $request = new self($plugin, '', $operation);
        $request->done = true;
        $request->value = $value;
        return $request;
    }

    /**
     * @internal The Surface Go phone executes this request and returns its result.
     * @param array<array-key, array|\stdClass|string|int|float|bool|null> $payload
     */
    public static function remote(string $plugin, string $operation, array $payload): self
    {
        $request = new self($plugin, '', $operation);
        $request->remote = true;
        Nsh::call('Preview.plugin', [$plugin, $operation, (object) $payload], static function (
            array|\stdClass|string|int|float|bool|null $value,
            ?string $error,
        ) use ($request, $plugin, $operation): void {
            $request->value = $value;
            if ($error !== null) {
                $request->error = new NativePluginException($plugin, $operation, $error);
            }
            $request->done = true;
        });
        return $request;
    }

    public function poll(): bool
    {
        if ($this->remote || $this->done) {
            return $this->done;
        }
        try {
            if ($this->preparation !== null) {
                if (!Native::prepare($this->plugin, $this->operation)) {
                    return false;
                }
                $request = self::fromValue(
                    $this->plugin,
                    $this->operation,
                    Native::call($this->plugin, $this->operation, $this->preparation),
                );
                $this->preparation = null;
                $this->id = $request->id;
                $this->value = $request->value;
                $this->done = $request->done;
                return $this->done;
            }
            $status = Native::call($this->plugin, 'poll', ['request' => $this->id]);
            if (!is_array($status) || !is_bool($status['done'] ?? null)) {
                throw new RuntimeException('Invalid native request status.');
            }
            if (!$status['done']) {
                return false;
            }
            if (!array_key_exists('value', $status)) {
                throw new RuntimeException('Native request completed without a result.');
            }
            $this->value = Json::value($status['value']);
        } catch (NativePluginException $error) {
            $this->error = new NativePluginException($this->plugin, $this->operation, $error->reason);
        } catch (Throwable $error) {
            $this->error = $error;
        }
        $this->done = true;
        return true;
    }

    public function result(): array|\stdClass|string|int|float|bool|null
    {
        if (!$this->done) {
            throw new LogicException('Native request is still pending.');
        }
        if ($this->error !== null) {
            throw $this->error;
        }
        return $this->value;
    }

    public function then(Closure $onSuccess, ?Closure $onError = null): self
    {
        $this->callbacks[] = [$onSuccess, $onError];
        self::$pending[spl_object_id($this)] = $this;
        return $this;
    }

    /** @internal The embedded host can sleep when no completion needs polling. */
    public static function hasPending(): bool
    {
        return self::$pending !== [];
    }

    /** @internal Called by the host event loop. */
    public static function tick(): bool
    {
        $changed = false;
        foreach (self::$pending as $key => $request) {
            if (!$request->poll()) {
                continue;
            }
            unset(self::$pending[$key]);
            $callbacks = $request->callbacks;
            $request->callbacks = [];
            $changed = true;
            foreach ($callbacks as $index => [$success, $error]) {
                try {
                    if ($request->error !== null) {
                        if ($error === null) {
                            throw $request->error;
                        }
                        $error($request->error);
                    } else {
                        $success($request->value);
                    }
                } catch (Throwable $failure) {
                    // Surface the exception immediately. Resume with the next
                    // subscriber before any callbacks registered during delivery.
                    if (($index + 1) < count($callbacks)) {
                        $request->callbacks = [
                            ...array_slice($callbacks, $index + 1),
                            ...$request->callbacks,
                        ];
                        self::$pending[$key] = $request;
                    }
                    throw $failure;
                }
            }
        }
        return $changed;
    }
}
