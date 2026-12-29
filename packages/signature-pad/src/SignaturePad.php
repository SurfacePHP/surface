<?php

declare(strict_types=1);

namespace Surface\SignaturePad;

use InvalidArgumentException;

final class SignaturePad
{
    private array $strokes = [];

    public function __construct(private readonly int $width, private readonly int $height)
    {
        if ($width <= 0 || $height <= 0) {
            throw new InvalidArgumentException('Empty canvas');
        }
    }

    /** Record one pointer-down to pointer-up sequence. */
    public function stroke(array $points): void
    {
        if (!$points) {
            throw new InvalidArgumentException('Missing stroke');
        }
        $coords = [];
        foreach ($points as $point) {
            if (!is_array($point) || !array_is_list($point) || count($point) !== 2) {
                throw new InvalidArgumentException('Expected [x, y]');
            }
            foreach ([$this->width, $this->height] as $axis => $max) {
                $n = $point[$axis];
                if ((!is_int($n) && !is_float($n)) || !is_finite($n) || $n < 0 || $n > $max) {
                    throw new InvalidArgumentException('Point outside canvas');
                }
            }
            $coords[] = implode(',', $point);
        }
        if (count($coords) === 1) {
            $coords[] = $coords[0];
        }
        $this->strokes[] = 'M' . implode(' L', $coords);
    }

    public function undo(): bool
    {
        return array_pop($this->strokes) !== null;
    }

    public function svg(): string
    {
        $path = implode(' ', $this->strokes);
        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $this->width $this->height\">"
            . "<path fill=\"none\" stroke=\"black\" stroke-linecap=\"round\" stroke-linejoin=\"round\" d=\"$path\"/></svg>";
    }
}
