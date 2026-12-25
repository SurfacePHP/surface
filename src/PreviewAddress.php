<?php

declare(strict_types=1);

namespace Surface;

use InvalidArgumentException;

/** @internal Validate a Surface Go pairing address and token. */
final class PreviewAddress
{
    public static function endpoint(string $url, #[\SensitiveParameter] string $token): string
    {
        if (
            !preg_match('~\Ahttp://(localhost|[0-9.]+):([0-9]{1,5})/?\z~', trim($url, " \r\n\t"), $parts)
            || !self::localHost($parts[1])
            || (int) $parts[2] < 1
            || (int) $parts[2] > 65535
        ) {
            throw new InvalidArgumentException('Enter a local HTTP server address with its port.');
        }
        if (!preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token)) {
            throw new InvalidArgumentException(
                'The pairing token must contain 43 letters, digits, hyphens or underscores.',
            );
        }
        return 'http://' . $parts[1] . ':' . (int) $parts[2] . '/preview';
    }

    private static function localHost(string $host): bool
    {
        if ($host === 'localhost') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        [$first, $second] = array_map('intval', explode('.', $host));
        return (
            $first === 127
            || $first === 10
            || $first === 192
            && $second === 168
            || $first === 172
            && $second >= 16
            && $second <= 31
        );
    }
}
