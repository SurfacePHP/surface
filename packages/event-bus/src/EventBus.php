<?php

declare(strict_types=1);

namespace Surface\EventBus;

use InvalidArgumentException;

final class EventBus
{
    private int $serial = 0;
    private array $listeners = [];

    public function on(string $event, callable $listener, int $priority = 0, bool $once = false): int
    {
        if ($event === '') {
            throw new InvalidArgumentException('Missing event name');
        }
        $this->listeners[++$this->serial] = compact('event', 'listener', 'priority', 'once');
        return $this->serial;
    }

    public function off(int $token): bool
    {
        $found = isset($this->listeners[$token]);
        unset($this->listeners[$token]);
        return $found;
    }

    public function emit(string $event, mixed $payload = null): array
    {
        $snapshot = array_filter($this->listeners, static fn($row) => $row['event'] === $event);
        uasort($snapshot, static fn($a, $b) => $b['priority'] <=> $a['priority']);
        $results = [];
        foreach ($snapshot as $id => $row) {
            if (!isset($this->listeners[$id])) {
                continue;
            }
            if ($row['once']) {
                $this->off($id);
            }
            $results[] = ($row['listener'])($payload);
        }
        return $results;
    }
}
