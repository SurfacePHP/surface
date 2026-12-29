<?php

declare(strict_types=1);

namespace Surface\FuzzySearch;

use InvalidArgumentException;

final class FuzzySearch
{
    /** Greedy, case-insensitive subsequence search. Positions are Unicode code point offsets. */
    public static function match(string $query, string $text): ?array
    {
        $letters = preg_split('//u', $query, -1, PREG_SPLIT_NO_EMPTY);
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($letters === false || $chars === false) {
            throw new InvalidArgumentException('Expected UTF-8');
        }
        $positions = [];
        $score = 0;
        $i = 0;
        foreach ($letters as $letter) {
            $start = $i;
            $pattern = '/^' . preg_quote($letter, '/') . '$/iuD';
            while (isset($chars[$i]) && !preg_match($pattern, $chars[$i])) {
                ++$i;
            }
            if (!isset($chars[$i])) {
                return null;
            }
            $score += ($start === $i ? 10 : 0) - ($i - $start);
            if (!$i || preg_match('/[\s_.-]/u', $chars[$i - 1])) {
                $score += 5;
            }
            $positions[] = $i++;
        }
        return compact('positions', 'score');
    }

    public static function search(string $query, iterable $labels, int $limit = 20): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be positive');
        }
        $hits = [];
        foreach ($labels as $key => $label) {
            $match = self::match($query, $label);
            if ($match !== null) {
                $hits[] = compact('key', 'label') + $match;
            }
        }
        usort($hits, static fn($a, $b) => $b['score'] <=> $a['score']);
        return array_slice($hits, 0, $limit);
    }
}
