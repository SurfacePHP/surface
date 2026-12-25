<?php

declare(strict_types=1);

use Surface\Biometrics\Biometrics;
use Surface\NativeRequest;

$autoload = dirname(__DIR__).'/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3).'/autoload.php';
require_once dirname(__DIR__).'/src/Biometrics.php';

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    if ($plugin !== 'biometrics') {
        throw new LogicException('Unexpected plugin');
    }
    $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $value = match ($operation) {
        'isAvailable' => $data === []
            ? ['request' => 'available'] : throw new LogicException('Unexpected payload'),
        'authenticate' => match ($data) {
            ['title' => 'Authenticate'] => ['request' => 'default'],
            ['title' => 'Unlock'] => ['request' => 'custom'],
            default => throw new LogicException('Unexpected title'),
        },
        'poll' => match ($data['request']) {
            'available', 'default', 'custom' => ['done' => true, 'value' => true],
        },
    };
    return json_encode(['ok' => true, 'value' => $value], JSON_THROW_ON_ERROR);
}

foreach ([Biometrics::isAvailable(), Biometrics::authenticate(), Biometrics::authenticate('Unlock')] as $request) {
    if (!$request instanceof NativeRequest || !$request->poll() || $request->result() !== true) {
        throw new LogicException('Unexpected biometrics request result');
    }
}

foreach (['', '  ', "test\0title"] as $invalid) {
    try {
        Biometrics::authenticate($invalid);
        throw new LogicException('Invalid prompt title accepted');
    } catch (InvalidArgumentException) {
    }
}

echo "Biometrics API tests passed\n";
