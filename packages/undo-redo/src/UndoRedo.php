<?php

declare(strict_types=1);

namespace Surface\UndoRedo;

use InvalidArgumentException;

final class UndoRedo
{
    private array $past = [];
    private array $future = [];

    public function __construct(private mixed $current, private readonly int $limit = 100)
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Positive history size required');
        }
    }

    public function value(): mixed
    {
        return $this->current;
    }

    public function commit(mixed $value): void
    {
        if ($value === $this->current) {
            return;
        }
        $this->past[] = $this->current;
        if (count($this->past) > $this->limit) {
            array_shift($this->past);
        }
        $this->future = [];
        $this->current = $value;
    }

    public function undo(): bool
    {
        if (!$this->past) {
            return false;
        }
        $this->future[] = $this->current;
        $this->current = array_pop($this->past);
        return true;
    }

    public function redo(): bool
    {
        if (!$this->future) {
            return false;
        }
        $this->past[] = $this->current;
        $this->current = array_pop($this->future);
        return true;
    }
}
