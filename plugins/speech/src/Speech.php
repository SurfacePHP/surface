<?php

declare(strict_types=1);

namespace Surface\Speech;

use Closure;
use Surface\Nsh;

final class Speech
{
    public static function available(Closure $then): string
    {
        return Nsh::call('Speech.available', then: $then);
    }

    public static function recognize(Closure $then, ?string $language = null, bool $interim = true): string
    {
        return Nsh::call('Speech.recognize', [['lang' => $language, 'interim' => $interim]], $then);
    }

    public static function next(string $session, Closure $then): string
    {
        return Nsh::call('Speech.next', [$session], $then);
    }

    public static function stop(string $session, ?Closure $then = null): string
    {
        return Nsh::call('Speech.stop', [$session], $then);
    }

    public static function abort(string $session, ?Closure $then = null): string
    {
        return Nsh::call('Speech.abort', [$session], $then);
    }
}
