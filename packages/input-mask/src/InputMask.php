<?php

declare(strict_types=1);

namespace Surface\InputMask;

use InvalidArgumentException;

final class InputMask
{
    private array $tokens;
    private int $slots;
    private const SLOTS = ['#' => '/^[0-9]$/D', 'A' => '/^\p{L}$/uD', '*' => '/^[\p{L}0-9]$/uD'];

    private static function chars(string $text): array
    {
        return preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: ($text === '' ? [] : throw new InvalidArgumentException('Invalid UTF-8'));
    }

    public function __construct(string $pattern)
    {
        $this->tokens = self::chars($pattern);
        $this->slots = count(array_intersect($this->tokens, array_keys(self::SLOTS)));
        if (!$this->slots) {
            throw new InvalidArgumentException('Mask needs at least one slot');
        }
    }

    public function format(string $raw): string
    {
        $input = self::chars($raw);
        $out = '';
        $index = 0;
        foreach ($this->tokens as $token) {
            if (!isset($input[$index]) && $index < $this->slots) {
                return $out;
            }
            if (!isset(self::SLOTS[$token])) {
                $out .= $token;
            } elseif (preg_match(self::SLOTS[$token], $input[$index])) {
                $out .= $input[$index++];
            } else {
                throw new InvalidArgumentException("Unexpected character at $index");
            }
        }
        if ($index !== count($input)) {
            throw new InvalidArgumentException('Too many characters');
        }
        return $out;
    }

    public function parse(string $formatted): string
    {
        $raw = '';
        foreach (self::chars($formatted) as $index => $char) {
            $token = $this->tokens[$index] ?? null;
            if (isset(self::SLOTS[$token])) {
                $raw .= $char;
            }
        }
        if ($this->format($raw) !== $formatted) {
            throw new InvalidArgumentException('Value does not match mask');
        }
        return $raw;
    }
}
