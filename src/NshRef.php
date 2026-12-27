<?php

declare(strict_types=1);

namespace Surface;

use Closure;
use InvalidArgumentException;

/** A reference to the currently mounted native element with this node ID. */
final readonly class NshRef
{
    public function __construct(
        public string $id,
    ) {
        if ($id === '' || trim($id) !== $id) {
            throw new InvalidArgumentException(
                'NSH reference IDs must be non-empty and have no surrounding whitespace.',
            );
        }
    }

    /** @param list<array|\stdClass|string|int|float|bool|null> $arguments Arguments after the target node ID. */
    public function call(string $method, array $arguments = [], ?Closure $then = null): string
    {
        Json::assertList($arguments, 'NSH reference arguments must be a list.');
        return Nsh::call('Element.' . $method, [$this->id, ...$arguments], $then);
    }

    public function focus(?Closure $then = null): string
    {
        return $this->call('focus', then: $then);
    }

    /** Focus without scrolling the target into view. */
    public function focusInPlace(?Closure $then = null): string
    {
        return $this->call('focusInPlace', then: $then);
    }

    /**
     * JSON handle for native module and class parameters expecting a node.
     * @return array{'$nshRef': string}
     */
    public function handle(): array
    {
        return ['$nshRef' => $this->id];
    }

    public function blur(?Closure $then = null): string
    {
        return $this->call('blur', then: $then);
    }

    public function measure(Closure $then): string
    {
        return $this->call('measure', then: $then);
    }

    public function scrollTo(float $x, float $y, bool $animated = true, ?Closure $then = null): string
    {
        return $this->call('scrollTo', [$x, $y, $animated], $then);
    }

    /** Adjust a Scroll by a delta while preserving an active gesture or animation. */
    public function scrollBy(float $x, float $y, ?Closure $then = null): string
    {
        return $this->call('scrollBy', [$x, $y], $then);
    }
}
