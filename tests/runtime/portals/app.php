<?php

declare(strict_types=1);

use Surface\Location\Location;
use Surface\Screenshots\Screenshots;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

function portalChecks(string $case): Generator
{
    $home = getenv('HOME');
    $mode = static fn(string $name) => file_put_contents("$home/mode", $name);
    if ($case === 'screenshots') {
        verifyResult((yield Screenshots::isProtected()) === false, 'Unexpected protection');
        foreach ([true, false] as $enabled) {
            yield from expectNativeError(static fn() => Screenshots::protect($enabled), 'unsupported');
        }
        foreach ([
            Screenshots::watchRecording(...),
            Screenshots::nextRecordingChange(...),
            Screenshots::stopWatching(...),
        ] as $call) {
            yield from expectNativeError($call, 'recording events require');
        }
        verifyResult((yield Screenshots::isProtected()) === false, 'Unsupported setting changed');
    } elseif ($case === 'location') {
        yield from expectNativeError(Location::requestEnable(...), 'Android');
    } else {
        [$type, $scenario] = explode('-', $case, 2);
        foreach (explode('+', $scenario) as $step) {
            $mode($step);
            if ($step === 'shutdown') {
                $pending = $type === 'screen' ? Screenshots::capture() : Location::current();
                $until = microtime(true) + 3;
                while (!file_exists("$home/pending") && microtime(true) < $until && !$pending->poll()) {
                    usleep(10000);
                }
                verifyResult(file_exists("$home/pending") && !$pending->poll(), 'Expected outstanding request');
                break;
            }
            if ($type === 'screen') {
                if ($step !== 'valid') {
                    yield from expectNativeError(Screenshots::capture(...), match ($step) {
                        'cancel' => 'cancel',
                        'oversize' => 'too large',
                        'invalid' => 'invalid screenshot',
                        'remote' => 'nonlocal',
                        'timeout' => 'timed out',
                        default => '',
                    });
                    continue;
                }
                $image = yield Screenshots::capture();
                verifyResult(
                    is_string($image) && str_starts_with($image, "$home/data/") && is_file($image) && !is_link($image),
                    'Invalid screenshot path',
                );
                verifyResult(
                    hash_file('sha256', $image) === hash_file('sha256', "$home/Portal Ω.png"),
                    'Screenshot content mismatch',
                );
                verifyResult(
                    (fileperms($image) & 0777) === 0600 && (fileperms(dirname($image)) & 0777) === 0700,
                    'Screenshot permissions',
                );
                verifyResult(unlink($image), 'Screenshot cleanup');
            } elseif ($step === 'cancel') {
                verifyResult((yield Location::current()) === false, 'Cancellation');
            } elseif (!in_array($step, ['valid', 'fraction'], true)) {
                yield from expectNativeError(Location::current(...), match ($step) {
                    'invalid', 'badtime' => 'invalid location',
                    'timeout' => 'timed out',
                    default => '',
                });
            } else {
                $fix = yield Location::current();
                verifyResult(
                    $fix == [
                        'latitude' => 51.5,
                        'longitude' => -0.125,
                        'accuracy' => 8.5,
                        'timestamp' => $step === 'fraction' ? 1700000000123 : 1700000000000,
                    ],
                    'Incorrect fix or cross-session delivery',
                );
            }
        }
    }
    return "$case verified";
}

$case = getenv('SURFACE_OPERATION_PROBE');
if (!$case || !is_file(getenv('HOME') . '/.portal-fixture') || !getenv('DBUS_SESSION_BUS_ADDRESS')) {
    throw new LogicException('Run using linux-portals.php');
}
probePanel('Portal checks', [$case], portalChecks(...), 72);
