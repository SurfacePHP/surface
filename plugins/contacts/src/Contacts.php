<?php

declare(strict_types=1);

namespace Surface\Contacts;

use Surface\Native;
use Surface\NativeRequest;

final class Contacts
{
    public static function pick(): NativeRequest
    {
        return Native::request('contacts', 'pick');
    }

    public static function add(string $name, string $phone, string $email = '', bool $waitForResult = false): NativeRequest
    {
        if (trim($name) === '' || trim($phone) === '') {
            throw new \InvalidArgumentException('Invalid add arguments.');
        }
        return Native::request('contacts', 'add', compact('name', 'phone', 'email', 'waitForResult'));
    }
}
