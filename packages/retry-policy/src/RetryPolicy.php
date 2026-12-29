<?php

declare(strict_types=1);

namespace Surface\RetryPolicy;

use InvalidArgumentException;

final class RetryPolicy
{
    public function __construct(
        private readonly int $retries = 4,
        private readonly int $baseMs = 250,
        private readonly int $capMs = 30000,
    ) {
        if ($retries < 0 || $baseMs < 1 || $capMs < $baseMs || $capMs > 86400000) {
            throw new InvalidArgumentException('Invalid retry limits');
        }
    }

    /** One-based failed attempt; null means stop. Supply a random fraction for full jitter. */
    public function delay(int $failure, float $fraction = 1, int $retryAfterMs = 0): ?int
    {
        if ($failure < 1 || !is_finite($fraction) || $fraction < 0 || $fraction > 1 || $retryAfterMs < 0) {
            throw new InvalidArgumentException('Invalid failure or jitter');
        }
        if ($failure > $this->retries || $retryAfterMs > $this->capMs) {
            return null;
        }
        $window = min($this->capMs, $this->baseMs * 2 ** min(27, $failure - 1));
        return max($retryAfterMs, (int) floor($window * $fraction));
    }

    public function http(int $status, int $failure, int $retryAfterMs = 0): ?int
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('Invalid status');
        }
        return in_array($status, [408, 425, 429, 500, 502, 503, 504], true)
            ? $this->delay($failure, retryAfterMs: $retryAfterMs) : null;
    }
}
