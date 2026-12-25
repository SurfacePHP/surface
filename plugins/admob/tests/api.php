<?php

declare(strict_types=1);

use Surface\AdMob\AdMob;
use Surface\NativePluginException;
use Surface\NativeRequest;

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';
require_once dirname(__DIR__) . '/src/AdMob.php';

function requireAd(bool $condition): void
{
    if (!$condition) {
        throw new LogicException('Unexpected AdMob result');
    }
}

// A local test double for the PHP request contract. No ad network is contacted.
function surface_native_call(string $plugin, string $operation, string $payload): string
{
    global $responses, $pending;
    requireAd($plugin === 'admob');
    $arguments = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    if ($operation === 'poll') {
        requireAd($arguments === ['request' => 'test'] && $pending !== null);
        $value = $pending;
        $pending = null;
        return json_encode(is_string($value)
            ? ['ok' => false, 'error' => $value]
            : ['ok' => true, 'value' => ['done' => true, 'value' => $value]], JSON_THROW_ON_ERROR);
    }
    [$expected, $unit, $response] = array_shift($responses);
    requireAd($pending === null && $operation === $expected && $arguments === ($unit ? ['unit' => $unit] : []));
    $pending = $response;
    return '{"ok":true,"value":{"request":"test"}}';
}

$demo = 'ca-app-pub-3940256099942544/6300978111';
$pending = null;
$responses = [
    ['initialize', null, true],
    ['banner', null, 'Banner load timed out'],
    ['banner', $demo, true],
    ['hideBanner', null, true],
    ['interstitial', null, true],
    ['rewarded', null, ['earned' => false]],
    ['rewarded', null, ['earned' => true, 'amount' => 1, 'type' => 'test']],
];
foreach (['banner', 'interstitial', 'rewarded'] as $method) {
    foreach (['', 'invalid', "$demo\n", 'ca-app-pub-3940256099942544~3347511713'] as $bad) {
        try {
            AdMob::$method($bad);
            throw new LogicException('Invalid ad unit accepted');
        } catch (InvalidArgumentException) {
        }
    }
}
foreach ($responses as [$method, $unit, $expected]) {
    $request = $unit ? AdMob::$method($unit) : AdMob::$method();
    requireAd($request instanceof NativeRequest && $request->poll());
    try {
        requireAd($request->result() === $expected);
    } catch (NativePluginException $error) {
        requireAd($error->reason === $expected && $error->operation === $method);
    }
}
requireAd($responses === [] && $pending === null);
echo "AdMob demo selection, timeout, retry, dismissal and reward contracts passed\n";
