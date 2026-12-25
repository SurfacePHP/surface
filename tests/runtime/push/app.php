<?php

declare(strict_types=1);

use Surface\App;
use Surface\Push\Push;
use Surface\Signal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

$dir = getenv('SURFACE_DATA_DIR');
if (!$dir || !is_file("$dir/fixture") || !str_starts_with(getenv('SURFACE_NTFY_SERVER'), 'https://127.0.0.1:')) {
    throw new LogicException('Run with tests/linux-push.php');
}

function verifyPush(bool $ok, string $what): void
{
    if (!$ok) {
        throw new LogicException($what);
    }
    file_put_contents(getenv('SURFACE_DATA_DIR') . '/checks', "$what\n", FILE_APPEND);
}

function pushSteps(string $mode): Generator
{
    $room = 'test-room';
    [$available, $error] = yield Push::available(...);
    if ($mode === 'disabled') {
        verifyPush($available === false && $error === null, 'Invalid configuration');
        [$value, $error] = yield Push::register(...);
        verifyPush($value === null && is_string($error), 'Disabled registration');
        return 'Disabled';
    }
    verifyPush($available === true && $error === null, 'Configured');
    [$value, $error] = yield Push::token(...);
    verifyPush($value === null && $error === null, 'No early token');
    if ($mode === 'pending') {
        Push::register(static fn() => throw new LogicException('Registration resolved before closing'));
        return 'Waiting';
    }
    $failures = match ($mode) {
        'untrusted' => ['Untrusted TLS'],
        'badca' => ['Invalid CA'],
        default => ['Redirect', 'Access denied', 'Missing open', 'Deadline'],
    };
    foreach ($failures as $failure) {
        $start = hrtime(true);
        [$value, $error] = yield Push::register(...);
        verifyPush($value === null && is_string($error) && str_contains($error, 'Cannot subscribe'), $failure);
        if ($failure === 'Deadline') {
            $elapsed = (hrtime(true) - $start) / 1e9;
            verifyPush($elapsed >= 9.9 && $elapsed < 14, 'Bounded open deadline');
        }
        [$event, $error] = yield Push::nextEvent(...);
        verifyPush(($event['type'] ?? '') === 'registrationFailed' && $error === null, "$failure event");
        [$value, $error] = yield Push::token(...);
        verifyPush($value === null && $error === null, "$failure left no token");
    }
    if ($mode === 'untrusted' || $mode === 'badca') {
        return 'Untrusted';
    }
    [$token, $error] = yield Push::register(...);
    verifyPush(is_string($token) && hash_equals($room, $token) && $error === null, 'Registration');
    [$value, $error] = yield Push::token(...);
    verifyPush($value === $room && $error === null, 'Topic returned');
    [$event, $error] = yield Push::nextEvent(...);
    verifyPush(
        ($event['type'] ?? '') === 'token'
        && is_string($event['token'])
        && hash_equals($room, $event['token'])
        && $error === null,
        'Token event',
    );
    foreach (['one' => 'Test Ω', 'two' => 'After reconnect'] as $id => $message) {
        [$event, $error] = yield Push::nextEvent(...);
        verifyPush(
            $error === null
            && ($event['type'] ?? '') === 'notification'
            && $event['id'] === $id
            && $event['threadId'] === $room
            && $event['payload']['message'] === $message,
            "Notification $id",
        );
    }
    [$token, $error] = yield Push::register(...);
    verifyPush(is_string($token) && hash_equals($room, $token) && $error === null, 'Repeat registration');
    [$event, $error] = yield Push::nextEvent(...);
    verifyPush(($event['type'] ?? '') === 'token' && $error === null, 'No duplicate notification');
    $overlap = static function ($then): void {
        Push::nextEvent(static fn() => throw new LogicException('Unexpected event'));
        Push::nextEvent($then);
    };
    [$event, $error] = yield $overlap;
    verifyPush($event === null && is_string($error) && str_contains($error, 'already waiting'), 'One pending read');
    return 'Stream verified';
}

function advancePush(Generator $sequence, Signal $status, ?array $reply = null): void
{
    try {
        $call = $reply === null ? $sequence->current() : $sequence->send($reply);
        if ($sequence->valid()) {
            $call(static fn($value, $error) => advancePush($sequence, $status, [$value, $error]));
            return;
        }
        $status->value = $sequence->getReturn();
    } catch (Throwable $error) {
        $status->value = $error instanceof LogicException ? 'Failed: ' . $error->getMessage() : 'Failed';
    }
    file_put_contents(getenv('SURFACE_DATA_DIR') . '/result', $status->value);
}

$status = new Signal('Testing', key: false);
App::run(static fn() => new Text('status', $status->value, fontSize: 24), 'Subscription fixture', 500, 150);
advancePush(pushSteps(getenv('PUSH_TEST_MODE')), $status);
