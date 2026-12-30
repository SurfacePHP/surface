<?php

declare(strict_types=1);

use Surface\NativeRequest;
use Surface\NshCallbacks;

function surface_native_call(string $plugin, string $operation, string $payload): string
{
    if ($payload === '[]') {
        $reply = match ([$plugin, $operation]) {
            ['audio_recorder', 'status'] => ['state' => 'idle', 'granted' => false],
            ['audio_recorder', 'pause'], ['audio_recorder', 'resume'], ['audio_recorder', 'stop'] => 'invalid-state',
            ['audio_recorder', 'start'] => 'denied',
            ['audio_recorder', 'cancel'], ['sensors', 'cancel'] => false,
            ['in_app_review', 'backend'] => 'google-play',
            ['sensors', 'available'] => ['accelerometer' => true, 'gyroscope' => true],
            ['geocoding', 'available'], ['printing', 'available'] => true,
            ['geocoding', 'cancel'] => false,
            default => null,
        };
        if ($reply === 'invalid-state' || $reply === 'denied') {
            return json_encode(['ok' => false, 'error' => $reply], JSON_THROW_ON_ERROR);
        }
        if ($reply !== null) {
            return json_encode(['ok' => true, 'value' => $reply], JSON_THROW_ON_ERROR);
        }
    }
    if ([$plugin, $operation] === ['image_cropper', 'crop']) {
        return '{"ok":true,"value":"iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNg+M8AAAICAQB7CYF4AAAAAElFTkSuQmCC"}';
    }
    if ([$plugin, $operation] === ['sensors', 'read']) {
        return '{"ok":true,"value":{"x":0,"y":0,"z":9.8}}';
    }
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
for ($tick = 0; $tick < 4 && NativeRequest::hasPending(); ++$tick) {
    NativeRequest::tick();
}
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
