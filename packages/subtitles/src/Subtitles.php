<?php

declare(strict_types=1);

namespace Surface\Subtitles;

use InvalidArgumentException;

final class Subtitles
{
    private static function time(int $ms, string $separator): string
    {
        return sprintf('%02d:%02d:%02d%s%03d', intdiv($ms, 3600000), intdiv($ms, 60000) % 60,
            intdiv($ms, 1000) % 60, $separator, $ms % 1000);
    }

    /** Each cue is [startMs, endMs, plainText]. Overlapping cues are permitted. */
    public static function export(iterable $cues, string $format = 'vtt'): string
    {
        $separator = match ($format) {
            'vtt' => '.', 'srt' => ',', default => throw new InvalidArgumentException('Use srt or vtt'),
        };
        $out = $format === 'vtt' ? "WEBVTT\n\n" : '';
        $index = $previous = 0;
        foreach ($cues as $cue) {
            if (!is_array($cue) || !array_is_list($cue) || count($cue) !== 3
                || !is_int($cue[0]) || !is_int($cue[1]) || $cue[0] < $previous || $cue[1] <= $cue[0]
                || !is_string($cue[2]) || !preg_match('//u', $cue[2]) || str_contains($cue[2], "\0")) {
                throw new InvalidArgumentException('Invalid or unordered cue');
            }
            [$previous, $end, $text] = $cue;
            $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
            if ($text === '' || preg_match('/\n[ \t]*\n/', $text)) {
                throw new InvalidArgumentException('Empty cue line');
            }
            $out .= ++$index . "\n" . self::time($previous, $separator) . ' --> ' . self::time($end, $separator)
                . "\n" . strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']) . "\n\n";
        }
        return $format === 'srt' ? str_replace("\n", "\r\n", $out) : $out;
    }
}
