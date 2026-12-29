<?php

declare(strict_types=1);

namespace Surface\TaskQueue;

use InvalidArgumentException;

final class TaskQueue
{
    private array $jobs = [];
    private int $serial = 0;
    private int $clock = 0;

    public function enqueue(string $id, mixed $payload, int $due = 0): void
    {
        if ($id === '' || isset($this->jobs[$id]) || $due < 0) {
            throw new InvalidArgumentException('Invalid or duplicate task');
        }
        $this->jobs[$id] = compact('id', 'payload', 'due') + ['token' => null, 'attempt' => 0];
    }

    /** FIFO among ready jobs. Expired leases can be reclaimed with a fresh token. */
    public function claim(int $now, int $lease): ?array
    {
        if ($now < $this->clock || $lease < 1 || $now > PHP_INT_MAX - $lease) {
            throw new InvalidArgumentException('Invalid clock or lease');
        }
        $this->clock = $now;
        foreach ($this->jobs as $id => $job) {
            if ($job['due'] <= $now) {
                $job['token'] = ++$this->serial;
                $job['due'] = $now + $lease;
                ++$job['attempt'];
                return $this->jobs[$id] = $job;
            }
        }
        return null;
    }

    /** Acknowledge success or move the task to the back with a new due time. */
    public function finish(string $id, int $token, int $now, ?int $retryAt = null): bool
    {
        if ($now < $this->clock || ($retryAt !== null && $retryAt < $now)) {
            throw new InvalidArgumentException('Invalid clock or retry time');
        }
        $this->clock = $now;
        $job = $this->jobs[$id] ?? null;
        if (!$job || $job['token'] !== $token || $job['due'] <= $now) {
            return false;
        }
        unset($this->jobs[$id]);
        if ($retryAt !== null) {
            $job['token'] = null;
            $job['due'] = $retryAt;
            $this->jobs[$id] = $job;
        }
        return true;
    }

    public function cancel(string $id): bool
    {
        $found = isset($this->jobs[$id]);
        unset($this->jobs[$id]);
        return $found;
    }
}
