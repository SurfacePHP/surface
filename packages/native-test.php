<?php

declare(strict_types=1);

use Surface\NativePluginException;

require dirname(__DIR__) . '/autoload.php';
require dirname(__DIR__) . '/tests/support.php';

// A new process per API suite. Check arguments and the async protocol, including
// one incomplete poll before success or a provider error.
function surface_native_call(string $plugin, string $operation, string $payload): string
{
    global $expectedCall, $reply, $polls;
    $args = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    if ($operation !== 'poll') {
        ensure($polls === -1 && [$plugin, $operation, $args] === $expectedCall, "Wrong dispatch: $plugin/$operation");
        $polls = 0;
        return '{"ok":true,"value":{"request":"fixture"}}';
    }
    ensure($plugin === $expectedCall[0] && $args === ['request' => 'fixture'] && $polls < 2, 'Unexpected poll');
    return ++$polls === 1 ? '{"ok":true,"value":{"done":false}}' : json_encode($reply, JSON_THROW_ON_ERROR);
}

function probe(string $plugin, string $op, array $args, Closure $invoke, mixed $result, ?string $error = null): void
{
    global $expectedCall, $reply, $polls;
    $expectedCall = [$plugin, $op, $args];
    $polls = -1;
    $reply = $error === null ? ['ok' => true, 'value' => ['done' => true, 'value' => $result]]
        : ['ok' => false, 'error' => $error];
    $request = $invoke();
    ensure(!$request->poll() && $request->poll() && $request->poll() && $polls === 2, 'Wrong async lifecycle');
    try {
        ensure($request->result() === $result && $error === null, 'Wrong result');
    } catch (NativePluginException $failure) {
        ensure([$failure->plugin, $failure->operation, $failure->reason] === [$plugin, $op, $error], 'Wrong failure');
    }
}

function invalidInput(Closure $invoke): void
{
    try {
        $invoke();
        throw new LogicException('Invalid request accepted');
    } catch (InvalidArgumentException) {
    }
}
