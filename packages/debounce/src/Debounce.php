<?php

declare(strict_types=1);

namespace Surface\Debounce;

use InvalidArgumentException;

final class Debounce
{
    private array $pending = [];
    private int $clock = 0;

    public function __construct(private readonly int $delayMs, private readonly ?int $maxWaitMs = null)
    {
        if ($delayMs < 0 || ($maxWaitMs !== null && $maxWaitMs < $delayMs)) {
            throw new InvalidArgumentException('Invalid debounce interval');
        }
    }

    private function tick(int $now): void
    {
        if ($now < $this->clock) {
            throw new InvalidArgumentException('Clock moved backwards');
        }
        $this->clock = $now;
    }

    public function push(string $key, mixed $value, int $nowMs): void
    {
        $this->tick($nowMs);
        $first = $this->pending[$key]['first'] ?? $nowMs;
        $this->pending[$key] = compact('value', 'first', 'nowMs');
    }

    public function cancel(string $key): void
    {
        unset($this->pending[$key]);
    }

    public function drain(int $nowMs, bool $flush = false): array
    {
        $this->tick($nowMs);
        $ready = [];
        foreach ($this->pending as $key => $row) {
            if ($flush || $nowMs - $row['nowMs'] >= $this->delayMs
                || ($this->maxWaitMs !== null && $nowMs - $row['first'] >= $this->maxWaitMs)) {
                $ready[$key] = $row['value'];
                unset($this->pending[$key]);
            }
        }
        return $ready;
    }
}
