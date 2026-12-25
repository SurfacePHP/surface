<?php

declare(strict_types=1);

// Common UI for the standalone plugin probes. Each action is a generator:
// yield requests in order, catch platform errors and return a visible result.
use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\NativePluginException;
use Surface\NativeRequest;
use Surface\Signal;
use Surface\Text;

function verifyResult(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new LogicException($reason);
    }
}

function expectNativeError(Closure $start, string $message = ''): Generator
{
    try {
        yield $start();
    } catch (NativePluginException $failure) {
        verifyResult(
            $failure->reason !== '' && ($message === '' || str_contains($failure->reason, $message)),
            "Unexpected error for {$failure->operation}",
        );
        return;
    }
    throw new LogicException('Expected platform error');
}

function stepProbe(Generator $action, Signal $result, mixed $value = null, ?Throwable $failure = null): void
{
    try {
        $request = $failure
            ? $action->throw($failure)
            : (func_num_args() === 2 ? $action->current() : $action->send($value));
        if (!$action->valid()) {
            $result->value = $action->getReturn();
            return;
        }
        verifyResult($request instanceof NativeRequest, 'Expected a native request');
        $request->then(
            static fn($next) => stepProbe($action, $result, $next),
            static fn(Throwable $e) => stepProbe($action, $result, null, $e),
        );
    } catch (Throwable $error) {
        // Never show provider payloads, app credentials or arbitrary error strings.
        $result->value = $error instanceof LogicException
            ? 'Failed: ' . $error->getMessage()
            : 'Failed: ' . $error::class . ' line ' . $error->getLine();
    }
}

function probePanel(string $title, array $actions, Closure $scenario, int $timeout = 40): void
{
    $result = new Signal('Ready', key: false);
    $start = static function (string $name) use ($scenario, $actions, $result): void {
        if ($result->value !== 'Working' && in_array($name, $actions, true)) {
            $result->value = 'Working';
            stepProbe($scenario($name), $result);
        }
    };
    if ($name = getenv('SURFACE_OPERATION_PROBE')) {
        verifyResult(in_array($name, $actions, true), 'Invalid probe action');
        $start($name);
        $deadline = microtime(true) + $timeout;
        while ($result->value === 'Working' && microtime(true) < $deadline) {
            NativeRequest::tick();
            usleep(10000);
        }
        verifyResult($result->value !== 'Working' && !str_starts_with($result->value, 'Failed:'), $result->value);
        App::run(new Text('result', $result->value));
        return;
    }
    App::run(
        static fn() => new Column(
            'panel',
            [
                new Text('result', $result->value, fontSize: 19),
                ...array_map(
                    static fn($label, $i) => new Button(
                        "action-$i",
                        $label,
                        static fn() => $start($label),
                        disabled: $result->value === 'Working',
                    ),
                    $actions,
                    array_keys($actions),
                ),
            ],
            padding: 16,
            spacing: 8,
        ),
        $title,
    );
}
