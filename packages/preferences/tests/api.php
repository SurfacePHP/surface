<?php

declare(strict_types=1);

use Surface\Preferences\Preferences;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/support.php';
require dirname(__DIR__) . '/src/Preferences.php';

$root = workspace('preferences');
ensure(putenv("SURFACE_DATA_DIR=$root"), 'Missing test storage');
$one = new Preferences('demo', 'one');
$two = new Preferences('demo', 'two');
foreach ([false, true, 0, -100, 1.0, '', 'ночь', [], ['red', 'blue']] as $value) {
    $one->set('../theme', $value);
    ensure((new Preferences('demo', 'one'))->get('../theme') === $value, 'Failed to reopen preference');
    ensure(!$two->has('../theme') && $two->get('../theme', 'auto') === 'auto', 'Profile leak');
}
foreach ([['', true], ["bad\0key", false], ['../theme', [1]], ['../theme', ['a' => 'b']]] as [$key, $value]) {
    try {
        $one->set($key, $value);
        throw new RuntimeException('Invalid preference accepted');
    } catch (InvalidArgumentException) {
    }
}
ensure($one->get('../theme') === ['red', 'blue'], 'Invalid update replaced existing data');
$files = glob("$root/preferences/*.json");
ensure(count($files) === 1, 'Unexpected storage path');
file_put_contents($files[0], '{');
try {
    $one->get('../theme', 'auto');
    throw new RuntimeException('Silently accepted corrupt data');
} catch (JsonException) {
}
ensure($one->remove('../theme') && !$one->remove('../theme'), 'Incorrect removal status');
echo "Preferences: reopen, profiles, types, invalid input, corruption and removal passed\n";
