<?php

declare(strict_types=1);

use Surface\App;
use Surface\Button;
use Surface\Column;
use Surface\Native;
use Surface\NativePluginException;
use Surface\SecureStorage\SecureStorage;
use Surface\Signal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

function checkStorage(bool $ok, string $message): void
{
    if (!$ok) {
        throw new LogicException($message);
    }
}

// This runner uses only a disposable app ID and synthetic values. Never print
// provider responses or payloads, even on a failed assertion.
function storageScenario(string $scenario): Generator
{
    $key = 'surface-probe-Ω';
    $value = "test-only\0Пример🔒";
    if ($scenario === 'absent') {
        checkStorage((yield SecureStorage::get($key)) === null, 'Scope not isolated');
        return 'Isolated';
    }
    if ($scenario === 'unavailable') {
        try {
            yield SecureStorage::set($key, $value);
        } catch (NativePluginException $e) {
            checkStorage(!str_contains($e->reason, 'test-only'), 'Provider leaked payload');
            return 'Unavailable';
        }
        throw new LogicException('Missing provider accepted');
    }
    if ($scenario === 'create') {
        foreach (['', str_repeat('x', 257), str_repeat('🔒', 129)] as $invalid) {
            try {
                yield SecureStorage::get($invalid);
                throw new LogicException('Accepted bad name');
            } catch (NativePluginException $e) {
                checkStorage(
                    $e->reason !== '' && ($invalid === '' || !str_contains($e->reason, $invalid)),
                    'Bad error',
                );
            }
        }
        try {
            yield SecureStorage::set($key, str_repeat('x', 65537));
            throw new LogicException('Accepted oversized value');
        } catch (NativePluginException $e) {
            checkStorage($e->reason !== '' && strlen($e->reason) < 256, 'Bad length error');
        }
        checkStorage((yield SecureStorage::get($key)) === null, 'Expected new storage');
        checkStorage((yield SecureStorage::set($key, '')) === true, 'Empty write');
        checkStorage((yield SecureStorage::get($key)) === '', 'Empty read');
        checkStorage((yield SecureStorage::set($key, $value)) === true, 'Update');
        checkStorage((yield SecureStorage::get($key)) === $value, 'Read after write');
        return 'Created';
    }
    checkStorage((yield SecureStorage::get($key)) === $value, 'Restart lost value');
    if ($scenario === 'reset') {
        checkStorage((yield Native::request('test_storage', 'reset')) === true, 'Fixture did not reset');
        for ($i = 0; $i < 2; ++$i) {
            try {
                yield SecureStorage::get($key);
                throw new LogicException('Missing key returned data');
            } catch (NativePluginException $e) {
                checkStorage(
                    $e->reason === 'Secure storage unavailable or encrypted data cannot be accessed',
                    'Bad reset error',
                );
            }
        }
        checkStorage((yield Native::request('test_storage', 'retained')) === true, 'Read changed storage');
        checkStorage((yield SecureStorage::delete($key)) === true, 'Discard old value');
        checkStorage((yield SecureStorage::set($key, $value)) === true, 'New write');
        checkStorage((yield SecureStorage::get($key)) === $value, 'New read');
        return 'Reset recovered';
    }
    checkStorage($scenario === 'remove', 'Unknown scenario');
    checkStorage((yield SecureStorage::delete($key)) === true, 'Delete');
    checkStorage((yield SecureStorage::delete($key)) === true, 'Repeat delete');
    checkStorage((yield SecureStorage::get($key)) === null, 'Deleted item found');
    return 'Removed';
}

function runStorage(Generator $scenario, Signal $result, mixed $value = null, ?Throwable $error = null): void
{
    try {
        $next = $error
            ? $scenario->throw($error)
            : (func_num_args() === 2 ? $scenario->current() : $scenario->send($value));
        if (!$scenario->valid()) {
            $result->value = $scenario->getReturn();
            return;
        }
        $next->then(
            static fn($v) => runStorage($scenario, $result, $v),
            static fn(Throwable $e) => runStorage($scenario, $result, null, $e),
        );
    } catch (Throwable $e) {
        $result->value = $e instanceof LogicException
            ? $e->getMessage()
            : 'Storage operation failed at ' . $e->getLine();
    }
}

$result = new Signal('Ready', key: false);
$action = static function (string $name) use ($result): void {
    if ($result->value !== 'Working') {
        $result->value = 'Working';
        runStorage(storageScenario($name), $result);
    }
};
if ($scenario = getenv('SURFACE_STORAGE_PROBE')) {
    checkStorage(
        str_starts_with((string) getenv('SURFACE_APP_ID'), 'dev.surfacephp.teststorage'),
        'Test application required',
    );
    $action($scenario);
    $start = microtime(true);
    while ($result->value === 'Working' && (microtime(true) - $start) < 10) {
        \Surface\NativeRequest::tick();
        usleep(10000);
    }
    App::run(new Text('response', 'Storage result: ' . $result->value));
} else {
    App::run(
        static fn() => new Column(
            'root',
            [
                new Text('result', $result->value, fontSize: 20),
                ...array_map(
                    static fn($op) => new Button($op, ucfirst($op), static fn() => $action($op)),
                    ['create', 'reset', 'remove', 'absent'],
                ),
            ],
            padding: 16,
            spacing: 8,
        ),
        'Storage fixture',
    );
}
