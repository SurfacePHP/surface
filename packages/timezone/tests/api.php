<?php

declare(strict_types=1);

use Surface\NativePluginException;
use Surface\Timezone\Timezone;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Timezone.php';

function surface_native_call(string $plugin, string $op, string $payload): string
{
    static $count = 0;
    ensure([$plugin, $op, $payload] === ['timezone', 'current', '{"timestamp":0}'], 'Wrong zone request');
    return match (++$count) {
        1 => '{"ok":true,"value":{"id":"UTC","offsetSeconds":0}}',
        2 => '{"ok":false,"error":"unavailable"}',
        3 => '{"ok":true,"value":{"id":"Asia/Tokyo","offsetSeconds":32400}}',
    };
}

$before = date_default_timezone_get();
$zone = 'America/New_York';
ensure(Timezone::instants($zone, '2024-03-10 02:30:00') === [], 'DST gap');
ensure(Timezone::instants($zone, '2024-11-03 01:30:00') === [1730611800, 1730615400], 'DST overlap');
ensure(Timezone::instants('Pacific/Apia', '2011-12-30 12:00:00') === [], 'Skipped day');
ensure(Timezone::instants('UTC', '1970-01-01 00:00:00') === [0], 'Epoch');
ensure(Timezone::at('Asia/Kathmandu', 1704067200)->format('P') === '+05:45', 'Fractional hour');
foreach ([['Unknown/Zone', '2024-01-01 00:00:00'], ['UTC', '2023-02-29 00:00:00'], ['UTC', 'today']] as $args) {
    try {
        Timezone::instants(...$args);
        throw new RuntimeException('Invalid zone or date accepted');
    } catch (InvalidArgumentException) {
    }
}
ensure(Timezone::device(0)->result()['offsetSeconds'] === 0, 'Lost zero offset');
try {
    Timezone::device(0)->result();
    throw new RuntimeException('Missing device error');
} catch (NativePluginException $error) {
    ensure($error->reason === 'unavailable', 'Wrong device error');
}
ensure(Timezone::device(0)->result()['id'] === 'Asia/Tokyo' && date_default_timezone_get() === $before, 'Stale zone');
echo "Timezone: DST gaps, overlaps, skipped day, fractional offset, simulated change and retry passed\n";
