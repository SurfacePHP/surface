<?php

declare(strict_types=1);

namespace Surface\Csv;

use Generator;
use InvalidArgumentException;
use LengthException;

final readonly class Csv
{
    public function __construct(
        private string $separator = ',',
        private int $maxBytes = 8388608,
        private int $maxColumns = 1024,
    ) {
        if (!in_array($separator, [',', ';', "\t", '|'], true) || $maxBytes < 1 || $maxColumns < 1) {
            throw new InvalidArgumentException('Expected a supported delimiter and positive limits.');
        }
    }

    private function validate(string $text): void
    {
        if (strlen($text) > $this->maxBytes) {
            throw new LengthException('CSV byte limit exceeded.');
        }
        if (str_contains($text, "\0") || !preg_match('//u', $text)) {
            throw new InvalidArgumentException('Expected UTF-8 without NUL.');
        }
    }

    /** @return Generator<int,list<string>> */
    public function rows(string $text): Generator
    {
        $this->validate($text);
        $size = strlen($text);
        $i = str_starts_with($text, "\xef\xbb\xbf") ? 3 : 0;
        while ($i < $size) {
            $row = [];
            do {
                if (count($row) >= $this->maxColumns) {
                    throw new LengthException('CSV column limit exceeded.');
                }
                if (($text[$i] ?? '') === '"') {
                    $value = '';
                    ++$i;
                    while (true) {
                        $end = strpos($text, '"', $i);
                        if ($end === false) {
                            throw new InvalidArgumentException("Unclosed quote at byte $i.");
                        }
                        $value .= substr($text, $i, $end - $i);
                        $i = $end + 1;
                        if (($text[$i] ?? '') !== '"') {
                            break;
                        }
                        $value .= '"';
                        ++$i;
                    }
                } else {
                    $length = strcspn($text, $this->separator . "\"\r\n", $i);
                    $value = substr($text, $i, $length);
                    $i += $length;
                }
                $row[] = $value;
                $next = $text[$i] ?? '';
                if ($next !== '' && $next !== $this->separator && $next !== "\r" && $next !== "\n") {
                    throw new InvalidArgumentException("Unexpected character at byte $i.");
                }
                ++$i;
            } while ($next === $this->separator);
            if ($next === "\r" && ($text[$i] ?? '') === "\n") {
                ++$i;
            }
            yield $row;
        }
    }

    /** @param iterable<list<string>> $rows */
    public function encode(iterable $rows, bool $spreadsheet = false): string
    {
        $out = '';
        foreach ($rows as $row) {
            if (!is_array($row) || !$row || !array_is_list($row)) {
                throw new InvalidArgumentException('Expected a nonempty list of strings.');
            }
            if (count($row) > $this->maxColumns) {
                throw new LengthException('CSV column limit exceeded.');
            }
            foreach ($row as $i => $value) {
                if (!is_string($value)) {
                    throw new InvalidArgumentException('CSV fields must be strings.');
                }
                $this->validate($value);
                if ($spreadsheet && preg_match('/^(?:[\t\r\n]|[\s\p{Z}\p{Cf}]*[=+@＝＋＠－-])/u', $value)) {
                    $value = "'" . $value;
                }
                $field = ($i ? $this->separator : '') . '"' . str_replace('"', '""', $value) . '"';
                if (strlen($out) + strlen($field) + 2 > $this->maxBytes) {
                    throw new LengthException('CSV byte limit exceeded.');
                }
                $out .= $field;
            }
            $out .= "\r\n";
        }
        return $out;
    }
}
