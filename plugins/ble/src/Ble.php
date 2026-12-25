<?php

declare(strict_types=1);

namespace Surface\Ble;

use Surface\Native;
use Surface\NativeRequest;

final class Ble
{
    public static function available(): NativeRequest
    {
        return Native::request('ble', 'available');
    }

    public static function authorize(): NativeRequest
    {
        return Native::request('ble', 'authorize');
    }

    public static function requestEnable(): NativeRequest
    {
        return Native::request('ble', 'requestEnable');
    }

    public static function scan(int $seconds = 5): NativeRequest
    {
        if ($seconds < 1 || $seconds > 30) {
            throw new \InvalidArgumentException('Invalid scan arguments.');
        }
        return Native::request('ble', 'scan', compact('seconds'));
    }

    public static function connect(string $address, bool $wait = false): NativeRequest
    {
        // CoreBluetooth supplies an app-scoped peripheral UUID instead of a MAC.
        if (!preg_match('/\A(?:[0-9a-f]{2}:){5}[0-9a-f]{2}\z/i', $address)
            && !preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $address)) {
            throw new \InvalidArgumentException('Invalid connect arguments.');
        }
        return Native::request('ble', 'connect', compact('address', 'wait'));
    }

    public static function connectedName(): NativeRequest
    {
        return Native::request('ble', 'connectedName');
    }

    private static function target(string $service, string $characteristic): array
    {
        foreach ([$service, $characteristic] as $uuid) {
            if (!preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $uuid)) {
                throw new \InvalidArgumentException('Expected a full Bluetooth UUID.');
            }
        }
        return compact('service', 'characteristic');
    }

    public static function read(string $service, string $characteristic): NativeRequest
    {
        return Native::request('ble', 'read', self::target($service, $characteristic));
    }

    /** @param list<int> $bytes */
    public static function write(string $service, string $characteristic, array $bytes): NativeRequest
    {
        if (!array_is_list($bytes) || count($bytes) > 512) {
            throw new \InvalidArgumentException('Expected at most 512 bytes.');
        }
        foreach ($bytes as $byte) {
            if (!is_int($byte) || $byte < 0 || $byte > 255) {
                throw new \InvalidArgumentException('Expected unsigned bytes.');
            }
        }
        return Native::request('ble', 'write', self::target($service, $characteristic) + compact('bytes'));
    }

    public static function state(): NativeRequest
    {
        return Native::request('ble', 'state');
    }

    public static function disconnect(): NativeRequest
    {
        return Native::request('ble', 'disconnect');
    }
}
