<?php

declare(strict_types=1);

namespace Surface\RateLimiter;

use InvalidArgumentException;
use SplQueue;

final class RateLimiter
{
    private SplQueue $times;
    private int $clock = 0;

    public function __construct(private readonly int $limit, private readonly int $windowMs)
    {
        if ($limit < 1 || $windowMs < 1) {
            throw new InvalidArgumentException('Invalid window');
        }
        $this->times = new SplQueue();
    }

    public function remaining(int $nowMs): int
    {
        if ($nowMs < $this->clock) {
            throw new InvalidArgumentException('Clock moved backwards');
        }
        $this->clock = $nowMs;
        while (!$this->times->isEmpty() && $this->times->bottom() <= $nowMs - $this->windowMs) {
            $this->times->dequeue();
        }
        return $this->limit - $this->times->count();
    }

    /** Zero consumes a slot; otherwise returns milliseconds until the next opening. */
    public function acquire(int $nowMs): int
    {
        if ($this->remaining($nowMs) === 0) {
            return $this->windowMs - ($nowMs - $this->times->bottom());
        }
        $this->times->enqueue($nowMs);
        return 0;
    }
}
