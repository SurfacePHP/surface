<?php

declare(strict_types=1);

namespace Surface\Pdf;

use InvalidArgumentException;

/** @internal Read metrics and the Unicode BMP cmap from a trusted static TrueType font. */
final class TrueType
{
    private array $tables = [];
    private string $map;
    private int $segments;
    private int $units;
    private int $metrics;
    private int $glyphs;

    public function __construct(public readonly string $bytes)
    {
        if (strlen($bytes) > 16777216 || !str_starts_with($bytes, "\0\1\0\0")) {
            throw new InvalidArgumentException('Expected a TrueType font of at most 16 MiB.');
        }
        $count = self::word($bytes, 4);
        if ($count > 256 || strlen($bytes) < 12 + 16 * $count) {
            throw new InvalidArgumentException('Invalid font directory.');
        }
        for ($i = 12; $i < 12 + 16 * $count; $i += 16) {
            $name = substr($bytes, $i, 4);
            [$start, $length] = array_values(unpack('N2', $bytes, $i + 8));
            if ($start + $length > strlen($bytes) || isset($this->tables[$name])) {
                throw new InvalidArgumentException('Invalid font table.');
            }
            $this->tables[$name] = [$start, $length];
        }
        foreach (['glyf', 'loca', 'head', 'hhea', 'hmtx', 'maxp', 'OS/2', 'cmap'] as $name) {
            if (empty($this->tables[$name][1])) {
                throw new InvalidArgumentException("Missing $name table.");
            }
        }
        $this->units = $this->metric('head', 18);
        $this->metrics = $this->metric('hhea', 34);
        $this->glyphs = $this->metric('maxp', 4);
        if (!$this->metrics || !$this->units || $this->metrics > $this->glyphs
            || isset($this->tables['fvar']) || ($this->metric('OS/2', 8) & 0x202)) {
            throw new InvalidArgumentException('Unsupported font metrics or embedding restrictions.');
        }
        $cmap = substr($bytes, ...$this->tables['cmap']);
        $records = self::word($cmap, 2);
        for ($i = 4; $i < 4 + 8 * $records && $i + 8 <= strlen($cmap); $i += 8) {
            $platform = self::word($cmap, $i);
            if ($platform !== 0 && !($platform === 3 && self::word($cmap, $i + 2) === 1)) {
                continue;
            }
            $offset = unpack('N', $cmap, $i + 4)[1];
            if (self::word($cmap, $offset) !== 4) {
                continue;
            }
            $length = self::word($cmap, $offset + 2);
            $this->map = substr($cmap, $offset, $length);
            $this->segments = self::word($this->map, 6) >> 1;
            if ($this->segments && strlen($this->map) === $length && $length >= 16 + 8 * $this->segments) {
                return;
            }
        }
        throw new InvalidArgumentException('Expected a Unicode format 4 cmap.');
    }

    private static function word(string $data, int $offset): int
    {
        if (!isset($data[$offset + 1])) {
            throw new InvalidArgumentException('Truncated font.');
        }
        return unpack('n', $data, $offset)[1];
    }

    private function metric(string $name, int $offset): int
    {
        [$start, $length] = $this->tables[$name];
        if ($offset + 2 > $length) {
            throw new InvalidArgumentException("Truncated $name table.");
        }
        return self::word($this->bytes, $start + $offset);
    }

    public function descriptor(): string
    {
        $scaled = function (string $name, int $offset): int {
            $v = $this->metric($name, $offset);
            return (int) round(($v >= 32768 ? $v - 65536 : $v) * 1000 / $this->units);
        };
        $box = implode(' ', array_map(fn($i) => $scaled('head', $i), [36, 38, 40, 42]));
        $ascent = $scaled('hhea', 4);
        $descent = $scaled('hhea', 6);
        return "/FontBBox [$box] /Ascent $ascent /Descent $descent /CapHeight $ascent /StemV 80 /ItalicAngle 0";
    }

    /** @return array{int,int} Glyph index and advance in thousandths of an em. */
    public function glyph(int $code): array
    {
        $n = $this->segments;
        $lo = 0;
        $hi = $n;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if (self::word($this->map, 14 + 2 * $mid) < $code) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        $slot = 16 + 2 * ($n + $lo);
        if ($lo < $n && $code >= ($first = self::word($this->map, $slot))) {
            $delta = self::word($this->map, $slot + 2 * $n);
            $slot += 4 * $n;
            $range = self::word($this->map, $slot);
            $id = $range ? self::word($this->map, $slot + $range + 2 * ($code - $first)) : $code;
            if ($id && ($id = ($id + $delta) & 65535) && $id < $this->glyphs) {
                $width = $this->metric('hmtx', 4 * min($id, $this->metrics - 1));
                return [$id, (int) round(1000 * $width / $this->units)];
            }
        }
        throw new InvalidArgumentException(sprintf('Missing glyph U+%04X.', $code));
    }
}
