<?php

declare(strict_types=1);

use Surface\DevClient;
use Surface\PreviewAddress;

final class Servers
{
    public const USB = 'http://127.0.0.1:8765';
    public const LIMIT = 5;

    public static function normalize(string $address): string
    {
        $address = trim($address, " \r\n\t");
        if (!str_contains($address, '://')) {
            $address = 'http://'.$address;
        }
        if (!preg_match('~^http://(?:localhost|[0-9.]+):[0-9]{1,5}/?$~D', $address)
            || !(int) parse_url($address, PHP_URL_PORT)) {
            throw new InvalidArgumentException('Enter a local address with a port, e.g. 192.168.1.10:8765.');
        }
        // Reuse the SDK's local-network allowlist without requiring a live token for history.
        return substr(PreviewAddress::endpoint($address, str_repeat('x', 43)), 0, -strlen('/preview'));
    }

    public static function history(mixed $values, array $exclude = []): array
    {
        $result = [];
        foreach (is_array($values) ? $values : [] as $value) {
            if (!is_string($value)) {
                continue;
            }
            try {
                $server = self::normalize($value);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (!in_array($server, $exclude, true)) {
                $result[$server] = $server;
            }
            if (count($result) === self::LIMIT) {
                break;
            }
        }
        return array_values($result);
    }

    public static function pairing(#[SensitiveParameter] string $code): array
    {
        [$server, $token] = DevClient::pairing($code);
        return [self::normalize($server), $token];
    }
}
