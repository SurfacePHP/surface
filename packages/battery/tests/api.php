<?php

declare(strict_types=1);

use Surface\Battery\Battery;
use Surface\NativePluginException;

require dirname(__DIR__, 3) . '/autoload.php';
require dirname(__DIR__, 3) . '/tests/package-abi.php';
require dirname(__DIR__) . '/src/Battery.php';

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    static $attempt = 0;
    ensure([$plugin, $operation, $payload] === ['battery', 'status', '[]'], 'Wrong battery request');
    return match (++$attempt) {
        1 => '{"ok":true,"value":{"percent":0,"charging":null}}',
        2 => '{"ok":false,"error":"System battery unavailable"}',
        3 => '{"ok":true,"value":{"percent":95,"charging":true}}',
        default => throw new RuntimeException('Unexpected request'),
    };
}

ensure(Battery::status()->result() === ['percent' => 0, 'charging' => null], 'Lost zero or unknown state');
try {
    Battery::status()->result();
    throw new RuntimeException('Accepted missing battery');
} catch (NativePluginException $error) {
    ensure($error->reason === 'System battery unavailable', 'Wrong error');
}
ensure(Battery::status()->result() === ['percent' => 95, 'charging' => true], 'Cannot retry');
echo "PHP dispatch and retry passed (simulated transport)\n";
if (isset($argv[1])) {
    $call = nativeLibrary($argv[1], 'battery');
    foreach (['status', 'unknown', 'status'] as $operation) {
        $response = $call($operation, '[]');
        if ($operation === 'unknown' || !$response['ok']) {
            abiError($response);
            if ($operation === 'status') {
                ensure($response['error'] === 'System battery unavailable', 'Unexpected native failure');
                echo "No system battery: unavailable path passed\n";
            }
            continue;
        }
        $value = $response['value'];
        ensure(is_int($value['percent']) && $value['percent'] >= 0 && $value['percent'] <= 100
            && array_key_exists('charging', $value) && (is_bool($value['charging']) || $value['charging'] === null),
            'Bad native reading');
        echo "Native reading passed\n";
    }
}
