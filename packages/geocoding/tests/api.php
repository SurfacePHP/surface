<?php

declare(strict_types=1);

use Surface\Geocoding\Geocoding;

require dirname(__DIR__, 2) . '/native-test.php';
require dirname(__DIR__) . '/src/Geocoding.php';

probe('geocoding', 'available', [], Geocoding::available(...), false);
$args = ['address' => '東京', 'timeoutMs' => 500, 'locale' => 'ja-JP'];
$search = fn() => Geocoding::search('東京', 'ja-JP', 500);
foreach (['timeout', 'cancelled', 'unavailable'] as $error) {
    probe('geocoding', 'search', $args, $search, null, $error);
}
probe('geocoding', 'search', $args, $search, [['latitude' => 35.68, 'longitude' => 139.69, 'countryCode' => 'JP']]);
probe('geocoding', 'reverse', ['latitude' => 0, 'longitude' => -180, 'timeoutMs' => 10000],
    fn() => Geocoding::reverse(0, -180), []);
probe('geocoding', 'cancel', [], Geocoding::cancel(...), false);
foreach (['', '  ', "A\nB", "\xff", str_repeat('x', 513)] as $address) {
    invalidInput(fn() => Geocoding::search($address));
}
invalidInput(fn() => Geocoding::search('A', 'invalid'));
invalidInput(fn() => Geocoding::reverse(0, 0, timeoutMs: 30001));
invalidInput(fn() => Geocoding::reverse(INF, 0));
invalidInput(fn() => Geocoding::reverse(0, 181));
echo "Geocoding: validation, simulated lookup, reverse, timeout, cancellation and retry passed\n";
