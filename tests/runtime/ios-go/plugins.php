<?php

declare(strict_types=1);

// Run inside the instrumented Go launcher, through the installed Composer packages.
(static function (): void {
    $checks = [
        'device' => [\Surface\Device\Device::class, 'info', []],
        'camera' => [\Surface\Camera\Camera::class, 'isAvailable', []],
        'biometrics' => [\Surface\Biometrics\Biometrics::class, 'isAvailable', []],
        'permissions' => [\Surface\Permissions\Permissions::class, 'status', ['camera']],
        'network' => [\Surface\Network\Network::class, 'status', []],
        'force_update' => [\Surface\ForceUpdate\ForceUpdate::class, 'check', [1]],
        'ble' => [\Surface\Ble\Ble::class, 'state', []],
        'nfc' => [\Surface\Nfc\Nfc::class, 'available', []],
        'text_to_speech' => [\Surface\TextToSpeech\TextToSpeech::class, 'isSpeaking', []],
        'screenshots' => [\Surface\Screenshots\Screenshots::class, 'isProtected', []],
        'background_tasks' => [\Surface\BackgroundTasks\BackgroundTasks::class, 'drain', []],
        'shortcuts' => [\Surface\Shortcuts\Shortcuts::class, 'ids', []],
    ];
    $path = getenv('SURFACE_DATA_DIR') . '/plugins.jsonl';
    foreach ($checks as $name => [$class, $method, $args]) {
        $save = static function ($value) use ($path, $name, $class, $method): void {
            $line = json_encode([$name, $class, $method, $value], JSON_THROW_ON_ERROR) . "\n";
            if (file_put_contents($path, $line, FILE_APPEND) !== strlen($line)) {
                throw new RuntimeException('Incomplete plugin response');
            }
        };
        $result = $class::$method(...$args);
        if ($name === 'device') {
            $save($result);
        } else {
            $result->then($save, static fn($error) => $save($error->getMessage()));
        }
    }
})();
