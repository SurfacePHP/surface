<?php

declare(strict_types=1);

namespace Surface\UrlLauncher;

use Closure;
use InvalidArgumentException;
use Surface\Nsh;

final class UrlLauncher
{
    public static function web(string $url, ?Closure $then = null): string
    {
        if (!preg_match('~^https?://~i', $url) || preg_match('/[\x00-\x20\x7f\\\\]|%(?![a-f0-9]{2})/i', $url)
            || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_USER) !== null) {
            throw new InvalidArgumentException('Expected an HTTP(S) URL without embedded credentials.');
        }
        return self::launch($url, $then);
    }

    public static function email(string $address, string $subject = '', string $body = '', ?Closure $then = null): string
    {
        if (!filter_var($address, FILTER_VALIDATE_EMAIL) || preg_match('/[\x00-\x1f\x7f]/', $subject)
            || !preg_match('//u', $subject) || !preg_match('//u', $body) || str_contains($body, "\0")) {
            throw new InvalidArgumentException('Expected one email address, a single-line subject and UTF-8 text.');
        }
        $recipient = str_replace('%40', '@', rawurlencode($address));
        $fields = array_filter(compact('subject', 'body'), static fn($value) => $value !== '');
        $query = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        return self::launch("mailto:$recipient" . ($query === '' ? '' : "?$query"), $then);
    }

    public static function phone(string $number, ?Closure $then = null): string
    {
        return self::launch('tel:' . self::number($number), $then);
    }

    public static function sms(string $number, ?Closure $then = null): string
    {
        return self::launch('sms:' . self::number($number), $then);
    }

    private static function number(string $number): string
    {
        if (!preg_match('/^\+?[0-9]{1,15}$/D', $number)) {
            throw new InvalidArgumentException('Expected up to 15 digits with an optional leading +.');
        }
        return $number;
    }

    private static function launch(string $url, ?Closure $then): string
    {
        if (strlen($url) > 16384) {
            throw new InvalidArgumentException('Encoded link exceeds the NSH limit.');
        }
        return Nsh::call('Linking.openURL', [$url], $then);
    }
}
