<?php

declare(strict_types=1);

use Surface\Biometrics\Biometrics;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

probePanel(
    'Biometric probe',
    ['Invalid', 'Unavailable', 'Available', 'Unlock', 'Failure'],
    static function (string $name): Generator {
        if ($name === 'Invalid') {
            foreach (['', ' ', "a\0b"] as $bad) {
                try {
                    Biometrics::authenticate($bad);
                    throw new LogicException('Bad title');
                } catch (InvalidArgumentException) {
                }
            }
            return 'Bad titles rejected';
        }
        $available = yield Biometrics::isAvailable();
        verifyResult(is_bool($available), 'Availability type');
        if ($name === 'Available') {
            return $available ? 'Reader available' : 'No enrolled reader';
        }
        if ($name === 'Unavailable') {
            verifyResult(!$available, 'Expected an isolated reader');
            for ($i = 0; $i < 2; ++$i) {
                yield from expectNativeError(static fn() => Biometrics::authenticate());
                verifyResult((yield Biometrics::isAvailable()) === false, 'Unexpected availability');
            }
            return 'Unavailable twice';
        }
        verifyResult($available, 'Reader unavailable');
        if ($name === 'Failure') {
            yield from expectNativeError(static fn() => Biometrics::authenticate('Unlock test screen'));
            return 'Provider error';
        }
        $matched = yield Biometrics::authenticate('Unlock test screen');
        verifyResult(is_bool($matched), 'Authentication type');
        return $matched ? 'Match' : 'Cancelled';
    },
);
