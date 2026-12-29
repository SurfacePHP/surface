<?php

declare(strict_types=1);

use Surface\Sensors\Sensors;

require dirname(__DIR__, 2) . '/native-test.php';
require dirname(__DIR__) . '/src/Sensors.php';

probe('sensors', 'available', [], Sensors::available(...), ['accelerometer' => true, 'gyroscope' => false]);
foreach (['gyroscope', 'accelerometer'] as $sensor) {
    $args = ['sensor' => $sensor, 'timeoutMs' => 100];
    $read = fn() => Sensors::read($sensor, 100);
    foreach (['unavailable', 'timeout', 'busy', 'cancelled'] as $reason) {
        probe('sensors', 'read', $args, $read, null, $reason);
    }
    probe('sensors', 'read', $args, $read, ['x' => 0, 'y' => -0.75, 'z' => 1]);
}
probe('sensors', 'cancel', [], Sensors::cancel(...), true);
invalidInput(fn() => Sensors::read('gps'));
invalidInput(fn() => Sensors::read('accelerometer', 99));
invalidInput(fn() => Sensors::read('gyroscope', 10001));
echo "Sensors: simulated samples, cancellation, timeout, unavailable and retry passed\n";
