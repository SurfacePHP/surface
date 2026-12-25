<?php

declare(strict_types=1);

namespace Surface\TextToSpeech;

use Surface\Native;
use Surface\NativeRequest;

final class TextToSpeech
{
    public static function speak(string $text, string $language = '', float $rate = 1.0): NativeRequest
    {
        if (trim($text) === '' || !is_finite($rate) || $rate < 0.1 || $rate > 4) {
            throw new \InvalidArgumentException('Invalid speak arguments.');
        }
        return Native::request('text_to_speech', 'speak', compact('text', 'language', 'rate'));
    }

    public static function stop(): NativeRequest
    {
        return Native::request('text_to_speech', 'stop');
    }

    public static function isSpeaking(): NativeRequest
    {
        return Native::request('text_to_speech', 'isSpeaking');
    }
}
