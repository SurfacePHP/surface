<?php

declare(strict_types=1);

use Surface\Device\Device;
use Surface\Files\Files;
use Surface\Native;
use Surface\NativePluginException;
use Surface\NativeRequest;
use Surface\TextToSpeech\TextToSpeech;

require getenv('SURFACE_AUTOLOAD');
require dirname(__DIR__) . '/vendor/autoload.php';

function verifyBridge(bool $ok, string $message): void
{
    if (!$ok) {
        throw new LogicException($message);
    }
}

function completeBridge(NativeRequest $request): mixed
{
    $deadline = microtime(true) + 3;
    while (!$request->poll()) {
        verifyBridge(microtime(true) < $deadline, 'Pending operation timed out');
        usleep(10000);
    }
    return $request->result();
}

function deniedBridge(Closure $operation): void
{
    try {
        $operation();
    } catch (NativePluginException $error) {
        verifyBridge($error->reason === 'Operation not enabled for Web Mode', 'Unexpected denial reason');
        return;
    }
    throw new LogicException('Operation outside the allowlist was dispatched');
}

$home = getenv('HOME');
$action = getenv('SURFACE_OPERATION_PROBE');
verifyBridge(is_file("$home/fixture") && getenv('PATH') === "$home/bin", 'Run via web-plugins.php');
$socket = getenv('SURFACE_WEB_SOCKET');
$checks = [];
if ($action === 'disabled') {
    verifyBridge(!$socket && !function_exists('surface_native_call'), 'Bridge enabled by default');
    $checks[] = 'disabled';
} else {
    $root = $action === 'restart' ? '/tmp' : $home;
    verifyBridge(
        preg_match('~^' . preg_quote($root, '~') . '/surface-[0-9a-f]{24}/native$~D', $socket) === 1
        && filetype($socket) === 'socket'
        && (fileperms(dirname($socket)) & 0777) === 0700,
        'Unprotected socket',
    );
    $expected = ['platform' => 'linux', 'family' => 'unix', 'architecture' => 'x86_64'];
    verifyBridge(Device::info() == $expected, 'Allowed operation failed');
    deniedBridge(static fn() => Native::call('device', 'missing'));
    deniedBridge(static fn() => Native::call('missing', 'info'));
    deniedBridge(TextToSpeech::stop(...));
    verifyBridge(Device::info() == $expected, 'Bridge failed after denial');
    $checks = ['device', 'denied operation', 'denied plugin', 'denied stop', 'retry'];
    if ($action === 'no-poll') {
        deniedBridge(static fn() => completeBridge(TextToSpeech::isSpeaking()));
        $checks[] = 'denied poll';
    } else {
        verifyBridge(completeBridge(TextToSpeech::isSpeaking()) === false, 'Unexpected initial engine');
        verifyBridge(completeBridge(TextToSpeech::speak('Fixture Ω', 'en-US', 1.2)) === true, 'Engine failed');
        $deadline = microtime(true) + 3;
        while (!is_file("$home/tts-pids")) {
            verifyBridge(microtime(true) < $deadline, 'Missing test engine');
            usleep(20000);
        }
        deniedBridge(TextToSpeech::stop(...));
        verifyBridge(completeBridge(TextToSpeech::isSpeaking()) === true, 'Denied stop interrupted playback');
        $checks[] = 'active engine';
        $pending = Files::open('text/plain');
        while (!is_file("$home/picker-pid")) {
            verifyBridge(microtime(true) < $deadline && !$pending->poll(), 'Missing test picker');
            usleep(20000);
        }
        verifyBridge(!$pending->poll(), 'Expected an outstanding picker at shutdown');
        $checks[] = 'pending picker';
    }
}
$report = ['pid' => getmypid(), 'socket' => $socket, 'checks' => $checks];
file_put_contents("$home/response.tmp", json_encode($report, JSON_THROW_ON_ERROR));
rename("$home/response.tmp", "$home/response");
if ($action === 'crash') {
    sleep(10);
    throw new LogicException('Expected an interrupted host');
}
header('Content-Type: text/plain');
echo "Bridge check complete\n";
