<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/build.php';
function simulator(object $devices, string $model = 'iPhone'): string
{
    $choices = [];
    foreach ($devices as $runtime => $list) {
        foreach ($list as $device) {
            if (
                str_contains($runtime, '.iOS-')
                && str_starts_with($device->name, $model . ' ')
                && $device->isAvailable
            ) {
                $choices[$runtime] = $device->udid;
                break;
            }
        }
    }
    ensure($choices !== [], "Missing $model simulator");
    $runtime = trim(output(['python3', '-B', __DIR__ . '/ios_simulator.py', 'runtime', ...array_keys($choices)]));
    ensure(isset($choices[$runtime]), 'Unknown simulator runtime');
    return $choices[$runtime];
}

function launchSimulator(string $device, string $bundle): int
{
    $pid = trim(output(['python3', '-B', __DIR__ . '/ios_simulator.py', 'launch', $device, $bundle]));
    ensure((bool) preg_match('/^[1-9][0-9]*$/D', $pid), 'Missing simulator application PID');
    return (int) $pid;
}

if (realpath($argv[0]) === __FILE__) {
    echo simulator(readJson($argv[1])->devices) . "\n";
}
