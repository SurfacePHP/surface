<?php

declare(strict_types=1);

// Run against either the checkout or a staged SDK, with an optional standalone launcher.
require $argv[1] ?? dirname(__DIR__) . '/autoload.php';
if (isset($argv[2])) {
    require $argv[2];
}

use Surface\App;
use Surface\DevClient;
use Surface\PreviewAddress;

final class ScannerFixture
{
    public static array $answer;
    public static int $opened = 0;
}

function surface_native_call(string $plugin, string $operation, string $json): string
{
    if ($plugin === 'qr_scanner' && $operation === 'poll') {
        $answer = ScannerFixture::$answer;
        return json_encode(
            $answer['ok'] ? ['ok' => true, 'value' => ['done' => true, 'value' => $answer['value']]] : $answer,
            JSON_THROW_ON_ERROR,
        );
    }
    if ($plugin !== 'qr_scanner' || $operation !== 'scan') {
        throw new RuntimeException('Unexpected native request');
    }
    return json_encode([
        'ok' => true,
        'value' => ['request' => 'scan-' . ++ScannerFixture::$opened],
    ], JSON_THROW_ON_ERROR);
}

$failed = [];
$checks = 0;
$check = static function (bool $ok, string $name) use (&$failed, &$checks): void {
    ++$checks;
    if (!$ok) {
        $failed[] = $name;
    }
};
$url = 'http://127.0.0.1:8765';
$token = str_repeat('x', 43);
$prefix = 'surfacego://connect?';
$query = http_build_query(['server' => $url, 'token' => $token]);
$code = $prefix . $query;
$check(DevClient::pairing($code) === [$url, $token], 'standard code');
$check(DevClient::pairing($prefix . "token=$token&server=$url") === [$url, $token], 'reverse order');
foreach ([
    'duplicate address' => $code . "&server=$url",
    'duplicate token' => $prefix . "token=invalid&$query",
    'array field' => $prefix . "server[]=a&$query",
    'fragment' => $code . '#scan',
    'embedded NUL' => $prefix . "server=$url%00&token=$token",
    'bad port' => $prefix . "server={$url}abc&token=$token",
    'port zero' => $prefix . "server=http://localhost:0&token=$token",
    'extra field' => $code . '&mode=development',
    'missing token' => $prefix . "server=$url",
] as $name => $invalid) {
    try {
        DevClient::pairing($invalid);
        $check(false, $name);
    } catch (InvalidArgumentException $error) {
        $check(!str_contains($error->getMessage(), $token), $name);
    }
}
foreach (['http://localhost:0', 'http://localhost:84no', "http://localhost:84\0"] as $invalid) {
    try {
        PreviewAddress::endpoint($invalid, $token);
        $check(false, 'invalid manual address');
    } catch (InvalidArgumentException) {
        $check(true, 'invalid manual address');
    }
}
DevClient::run('Fixture', ['qr_scanner' => null]);
App::snapshot();
foreach ([['ok' => true, 'value' => $code], ['ok' => false, 'error' => 'Expired scan']] as $answer) {
    ScannerFixture::$answer = $answer;
    App::dispatch('dev-scan', 'press');
    App::dispatch('dev-plugins', 'click');
    App::dispatch('dev-back', 'click');
    $screen = App::tick() ?? App::snapshot();
    $check(
        str_contains($screen, 'dev-scan') && !str_contains($screen, $token) && !str_contains($screen, 'Expired scan'),
        'scan delivered after navigation',
    );
    if (!str_contains($screen, 'dev-scan')) {
        App::dispatch('dev-back', 'click');
    }
}
ScannerFixture::$answer = ['ok' => true, 'value' => $code];
App::dispatch('dev-scan', 'press');
$screen = App::tick() ?? '';
$check(ScannerFixture::$opened === 3 && str_contains($screen, 'dev-connect'), 'new scan accepted');
$screen = App::dispatch('dev-server', 'change', 'http://localhost:8766');
$check(!str_contains($screen, $token), 'old token removed on server change');
echo $checks - count($failed), "/$checks launcher checks passed\n";
foreach ($failed as $name) {
    echo "FAIL: $name\n";
}
exit($failed ? 1 : 0);
