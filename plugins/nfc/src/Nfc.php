<?php

declare(strict_types=1);

namespace Surface\Nfc;

use Surface\Native;
use Surface\NativeRequest;

final class Nfc
{
    /** Android: ask the user to enable NFC and return its state on return. */
    public static function requestEnable(): NativeRequest
    {
        return Native::request('nfc', 'requestEnable');
    }

    public static function available(): NativeRequest
    {
        return Native::request('nfc', 'available');
    }

    public static function read(): NativeRequest
    {
        return Native::request('nfc', 'read');
    }

    public static function inspect(bool $includeId = false): NativeRequest
    {
        return Native::request('nfc', 'inspect', compact('includeId'));
    }

    public static function write(string $text): NativeRequest
    {
        if (trim($text) === '' || strlen($text) > 32_000) {
            throw new \InvalidArgumentException('Invalid write arguments.');
        }
        return Native::request('nfc', 'write', compact('text'));
    }

    public static function cancel(): NativeRequest
    {
        return Native::request('nfc', 'cancel');
    }
}
