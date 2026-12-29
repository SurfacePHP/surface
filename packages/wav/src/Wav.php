<?php

declare(strict_types=1);

namespace Surface\Wav;

use InvalidArgumentException;

final class Wav
{
    /** Wrap interleaved signed little-endian 16-bit PCM. */
    public static function encode(string $pcm, int $rate, int $channels = 1): string
    {
        $length = strlen($pcm);
        if (!in_array($channels, [1, 2], true) || $rate < 1 || $rate > 384000
            || $length > 0xffffffff - 36 || $length % (2 * $channels)) {
            throw new InvalidArgumentException('Invalid PCM parameters');
        }
        return 'RIFF' . pack('V', 36 + $length) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, $channels, $rate, $rate * 2 * $channels, 2 * $channels, 16)
            . 'data' . pack('V', $length) . $pcm;
    }

    /** Parse the canonical 44-byte header. Reject extended headers or unknown chunks. */
    public static function decode(string $wav): array
    {
        if (strlen($wav) < 44) {
            throw new InvalidArgumentException('Truncated WAV header');
        }
        ['channels' => $channels, 'rate' => $rate] = unpack('vchannels/Vrate', $wav, 22);
        $pcm = substr($wav, 44);
        if (self::encode($pcm, $rate, $channels) !== $wav) {
            throw new InvalidArgumentException('Unsupported WAV layout or invalid length');
        }
        return compact('channels', 'rate', 'pcm') + ['frames' => intdiv(strlen($pcm), 2 * $channels)];
    }
}
