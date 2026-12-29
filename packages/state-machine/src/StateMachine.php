<?php

declare(strict_types=1);

namespace Surface\StateMachine;

use InvalidArgumentException;
use LogicException;

final class StateMachine
{
    public function __construct(private string $state, private readonly array $transitions)
    {
        if (!isset($transitions[$state])) {
            throw new InvalidArgumentException('Unknown initial state');
        }
        foreach ($transitions as $from => $events) {
            if (!is_string($from) || $from === '' || !is_array($events)) {
                throw new InvalidArgumentException('Expected named states with event maps');
            }
            foreach ($events as $event => $to) {
                if (!is_string($event) || $event === '' || !is_string($to) || !isset($transitions[$to])) {
                    throw new InvalidArgumentException('Invalid event or destination');
                }
            }
        }
    }

    public function state(): string
    {
        return $this->state;
    }

    public function events(): array
    {
        return array_keys($this->transitions[$this->state]);
    }

    public function send(string $event): string
    {
        return $this->state = $this->transitions[$this->state][$event]
            ?? throw new LogicException("Cannot send $event in $this->state");
    }
}
