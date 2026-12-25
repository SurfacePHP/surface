<?php

declare(strict_types=1);

use Surface\AdMob\AdMob;
use Surface\Native;
use Surface\NativePluginException;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/operations.php';

// Use only demo units in an isolated emulator. The app never initializes on
// startup and does not click, credit or transmit any ad results.
probePanel(
    'AdMob demo',
    ['Before', 'Initialize', 'Invalid', 'Banner', 'Hide', 'Interstitial', 'Rewarded'],
    static function (string $name): Generator {
        switch ($name) {
            case 'Before':
                yield from expectNativeError(static fn() => AdMob::banner(), 'Initialize AdMob first');
                verifyResult((yield AdMob::hideBanner()) === true, 'Initial hide');
                return 'Initialization required';
            case 'Initialize':
                verifyResult((yield AdMob::initialize()) === true, 'Initialize');
                verifyResult((yield AdMob::initialize()) === true, 'Initialize twice');
                return 'Demo ready';
            case 'Invalid':
                foreach (['banner', 'interstitial', 'rewarded'] as $method) {
                    try {
                        AdMob::$method('invalid');
                        throw new LogicException('Invalid unit accepted');
                    } catch (InvalidArgumentException) {
                    }
                    yield from expectNativeError(static fn() => Native::request('admob', $method, [
                        'unit' => 42,
                    ]), 'Invalid');
                }
                return 'Invalid units rejected';
            case 'Hide':
                verifyResult((yield AdMob::hideBanner()) === true, 'Hide');
                verifyResult((yield AdMob::hideBanner()) === true, 'Hide twice');
                return 'Banner removed';
        }
        try {
            $answer = yield match ($name) {
                'Banner' => AdMob::banner(),
                'Interstitial' => AdMob::interstitial(),
                'Rewarded' => AdMob::rewarded(),
            };
        } catch (NativePluginException $e) {
            verifyResult(
                $e->plugin === 'admob'
                && $e->operation === strtolower($name)
                && preg_match('/load failed: [0-9]+$|timed out$/D', $e->reason) === 1,
                "$name failure",
            );
            return "$name unavailable";
        }
        if ($name === 'Rewarded') {
            verifyResult(is_bool($answer['earned'] ?? null), 'Reward type');
            if ($answer['earned']) {
                verifyResult(is_numeric($answer['amount']) && is_string($answer['type']), 'Reward fields');
                return 'Demo reward earned';
            }
            verifyResult(!isset($answer['amount']) && !isset($answer['type']), 'Unexpected reward');
            return 'No reward';
        }
        verifyResult($answer === true, "$name result");
        return $name === 'Banner' ? 'Demo banner loaded' : 'Interstitial dismissed';
    },
);
