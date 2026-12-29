<?php

declare(strict_types=1);

use Surface\NativeRequest;
use Surface\NshCallbacks;

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    if ([$plugin, $operation, $payload] === ['timezone', 'current', '{"timestamp":1704067200}']) {
        return '{"ok":true,"value":{"id":"Asia/Kathmandu","offsetSeconds":20700}}';
    }
    if ([$plugin, $operation, $payload] === ['path_provider', 'directories', '[]']) {
        $data = getenv('SURFACE_DATA_DIR');
        $cache = "$data/test-cache";
        $temporary = "$data/test-tmp";
        foreach ([$cache, $temporary] as $root) {
            if (!is_dir($root)) {
                mkdir($root, 0700);
            }
        }
        return json_encode(['ok' => true, 'value' => compact('data', 'cache', 'temporary')], JSON_THROW_ON_ERROR);
    }
    if ([$plugin, $operation, $payload] !== ['battery', 'status', '[]']) {
        throw new RuntimeException('Unexpected battery request');
    }
    return match (getenv('PROBE_PHASE')) {
        '1' => '{"ok":true,"value":{"percent":37,"charging":false}}',
        '2' => '{"ok":true,"value":{"percent":84,"charging":true}}',
    };
}

require $argv[1] . '/app.php';
NativeRequest::tick();
for ($round = 0; $round < 2; ++$round) {
    $calls = NshCallbacks::calls();
    NshCallbacks::commitSnapshot();
    foreach ($calls as $call) {
        $value = match ($call['method']) {
            'App.info' => ['id' => 'dev.surfacephp.probes', 'name' => 'Mobile Probes',
                'version' => '2.3.1', 'build' => 71, 'development' => true],
            'App.dataDirectory' => '/example/path',
            'Linking.openURL' => $call['arguments'] === ['http://127.0.0.1:18765/surface-probe'],
        };
        NshCallbacks::complete(['id' => $call['id'], 'ok' => true, 'value' => $value]);
    }
}
