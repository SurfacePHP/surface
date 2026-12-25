<?php

declare(strict_types=1);

use Surface\App;
use Surface\DevClient;

$sdk = getenv('SURFACE_SDK_SOURCE');
if (!$sdk || !is_file("$sdk/autoload.php")) {
    throw new RuntimeException('Set SURFACE_SDK_SOURCE to a SurfacePHP SDK checkout with dependencies installed.');
}
require "$sdk/autoload.php";
require __DIR__ . '/../src/DevClient.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function surface_native_call(string $plugin, string $op, string $payload): string
{
    global $code;
    check($plugin === 'qr_scanner' && $op === 'scan', 'Unexpected native request');
    return json_encode(['ok' => true, 'value' => $code], JSON_THROW_ON_ERROR);
}

DevClient::run('Example (Dev)', []);
check(!str_contains(App::snapshot(), 'dev-scan'), 'Scanner must be optional');
foreach (['60@2x' => 120, '60@3x' => 180, '76@2x' => 152, '83.5@2x' => 167] as $suffix => $size) {
    $png = file_get_contents(__DIR__ . "/../branding/ios/SurfaceDev$suffix.png");
    check(str_starts_with($png, "\x89PNG\r\n\x1a\n") && substr($png, 16, 8) === pack('NN', $size, $size)
        && ord($png[25]) === 2, "Expected an opaque RGB icon for $suffix");
}
$icon = file_get_contents(__DIR__ . '/../branding/android/mipmap-anydpi-v33/surface_dev.xml');
foreach (['background', 'foreground', 'monochrome'] as $layer) {
    check(str_contains($icon, "<$layer "), "Missing adaptive icon layer: $layer");
}
check(str_contains(App::dispatch('dev-manual', 'click'), 'dev-connect'), 'Manual pairing missing');
App::dispatch('dev-back', 'click');
check(str_contains(App::dispatch('dev-setup', 'click'), 'adb reverse'), 'Missing USB setup');
check(str_contains(App::dispatch('dev-local', 'click'), '127.0.0.1:8765'), 'Unexpected USB endpoint');

DevClient::run('Example (Dev)', ['qr_scanner' => null, 'fixture' => ['read']]);
check(str_contains(App::snapshot(), 'dev-qr-icon'), 'Missing QR icon');
check(str_contains(App::dispatch('dev-plugins', 'click'), 'fixture'), 'Installed plugin missing');
App::dispatch('dev-back', 'click');
foreach ([null, 'invalid', 'surfacego://connect?server=https://example.org&token=bad'] as $code) {
    App::dispatch('dev-scan', 'press');
    App::tick();
    check(!str_contains(App::snapshot(), 'dev-connect'), 'Invalid scan opened confirmation');
}
$token = str_repeat('a', 43);
$code = 'surfacego://connect?' . http_build_query(['server' => 'http://127.0.0.1:8765', 'token' => $token]);
foreach (['&token=' . $token, '&server=http://localhost:8765', '&mode=dev'] as $suffix) {
    try {
        DevClient::pairing($code . $suffix);
        throw new RuntimeException('Unexpected pairing fields accepted');
    } catch (InvalidArgumentException) {
    }
}
App::dispatch('dev-scan', 'press');
App::dispatch('dev-setup', 'click');
App::dispatch('dev-back', 'click');
App::tick();
check(str_contains(App::snapshot(), 'dev-scan'), 'Late scan replaced the current screen');
App::dispatch('dev-scan', 'press');
App::tick();
check(str_contains(App::snapshot(), 'dev-connect'), 'Missing confirmation');
check(!str_contains(App::dispatch('dev-server', 'change', 'http://localhost:8766'), $token), 'Address kept old token');
App::dispatch('dev-token', 'change', $token);
App::dispatch('dev-back', 'click');
check(!str_contains(App::dispatch('dev-manual', 'click'), $token), 'Token retained after leaving confirmation');
echo "Launcher checks passed\n";
