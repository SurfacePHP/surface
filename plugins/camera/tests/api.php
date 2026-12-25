<?php

declare(strict_types=1);

use Surface\Camera\Camera;
use Surface\NativeRequest;

$autoload = dirname(__DIR__).'/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3).'/autoload.php';
require_once dirname(__DIR__).'/src/Camera.php';

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    if ($plugin !== 'camera') {
        throw new LogicException('Unexpected plugin');
    }
    $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $value = match ($operation) {
        'isAvailable', 'capture' => $data === []
            ? ['request' => $operation] : throw new LogicException('Unexpected payload'),
        'poll' => match ($data['request']) {
            'isAvailable' => ['done' => true, 'value' => true],
            'capture' => ['done' => true, 'value' => '/private/camera/capture.jpg'],
        },
    };
    return json_encode(['ok' => true, 'value' => $value], JSON_THROW_ON_ERROR);
}

foreach ([[Camera::isAvailable(), true], [Camera::capture(), '/private/camera/capture.jpg']] as [$request, $expected]) {
    if (!$request instanceof NativeRequest || !$request->poll() || $request->result() !== $expected) {
        throw new LogicException('Unexpected camera request result');
    }
}

echo "Camera API tests passed\n";
