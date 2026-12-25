<?php

declare(strict_types=1);

// Run with the official NTS PHP FFI extension in a disposable Windows profile.
// FFI is a test dependency only and is not enabled by the Surface runtime.
if (PHP_OS_FAMILY !== 'Windows' || getenv('SURFACE_APP_ID') !== 'dev.surfacephp.testdll') {
    throw new LogicException('Expected a disposable Windows profile');
}

function expectDll(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// @mago-expect lint:no-ffi -- Native ABI probe, guarded by the disposable profile check above.
function invokeDll(FFI $ffi, string $op, string $payload): array
{
    $result = $ffi->surface_plugin_call($op, $payload);
    expectDll($result !== null, 'Missing result');
    try {
        // @mago-expect lint:no-ffi -- Copy the returned buffer before freeing it.
        return json_decode(FFI::string($result), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        $ffi->surface_plugin_free($result);
    }
}

function rejected(array $answer): void
{
    expectDll(
        count($answer) === 2
        && $answer['ok'] === false
        && is_string($answer['error'])
        && $answer['error'] !== ''
        && !preg_match('/panic|timed out|busy|interrupted/i', $answer['error']),
        'Missing expected error',
    );
}

// @mago-expect lint:no-ffi -- The polling probe uses the same DLL handle.
function waitForDll(FFI $ffi, string $op, array $arguments): array
{
    $answer = invokeDll($ffi, $op, json_encode($arguments, JSON_THROW_ON_ERROR));
    if (isset($answer['value']['request'])) {
        $payload = json_encode(['request' => $answer['value']['request']], JSON_THROW_ON_ERROR);
        $deadline = microtime(true) + 6;
        do {
            $answer = invokeDll($ffi, 'poll', $payload);
            if (!$answer['ok']) {
                return $answer;
            }
            if ($answer['value']['done'] === true) {
                return ['ok' => true, 'value' => $answer['value']['value']];
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException("Unresolved $op");
    }
    return $answer;
}

$api = <<<'C'
    const char *surface_plugin_id(void);
    unsigned int surface_plugin_abi_version(void);
    char *surface_plugin_call(const char *op, const char *payload);
    void surface_plugin_free(char *reply);
    C;
$paths = glob($argv[1] . '/surface_plugin_*.dll');
expectDll($paths !== [], 'Missing DLL files');
$failed = false;
foreach ($paths as $file) {
    $id = substr(basename($file), strlen('surface_plugin_'), -4);
    try {
        // @mago-expect lint:no-ffi -- Load the DLL under test only in this process.
        $ffi = FFI::cdef($api, $file);
        expectDll($ffi->surface_plugin_id() === $id && $ffi->surface_plugin_abi_version() === 1, 'Wrong ID or ABI');
        $seen = [];
        foreach (['{}', '{', '{}', '{}'] as $payload) {
            $reply = invokeDll($ffi, 'acceptanceUnknownOperation', $payload);
            if ($reply['ok'] === true && $payload === '{}') {
                $handle = $reply['value']['request'];
                expectDll(is_string($handle) && $handle !== '' && !isset($seen[$handle]), 'Invalid handle');
                $seen[$handle] = true;
                rejected(invokeDll($ffi, 'poll', '{"request":"invalid"}'));
                $arg = json_encode(['request' => $handle], JSON_THROW_ON_ERROR);
                $deadline = microtime(true) + 5;
                do {
                    $reply = invokeDll($ffi, 'poll', $arg);
                    if (!$reply['ok'] || ($reply['value']['done'] ?? true) !== false) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                $again = invokeDll($ffi, 'poll', $arg);
                rejected($again);
                expectDll($again !== $reply, 'Reused handle');
            }
            rejected($reply);
        }
        if ($id === 'device') {
            $info = invokeDll($ffi, 'info', '{}');
            expectDll(
                $info['ok'] && $info['value']['platform'] === 'windows' && $info['value']['architecture'] === 'x86_64',
                'Wrong Device result',
            );
        }
        if ($id === 'files') {
            foreach (['read', 'close', 'read'] as $op) {
                $reply = invokeDll($ffi, $op, '{"id":"not-open"}');
                rejected($reply);
                expectDll(str_contains($reply['error'], 'closed'), 'Missing stale handle diagnostic');
            }
        }
        if ($id === 'biometrics' && getenv('SURFACE_WINE_TEST') === '1') {
            for ($i = 0; $i < 2; ++$i) {
                $status = waitForDll($ffi, 'isAvailable', []);
                expectDll($status === ['ok' => true, 'value' => false], 'Expected an absent biometric provider');
                rejected(waitForDll($ffi, 'authenticate', ['title' => 'Test']));
            }
            echo "Biometric service unavailable, retry verified\n";
        }
        echo "$id PASS ", hash_file('sha256', $file), "\n";
    } catch (Throwable $failure) {
        echo "$id FAIL ", $failure->getMessage(), "\n";
        $failed = true;
    }
}
if (isset($argv[2])) {
    expectDll(getenv('SURFACE_WINE_TEST') === '1' && $argv[2] === 'C:\Test\abi-extra.php', 'Invalid test extension');
    $verify = require $argv[2];
    expectDll($verify instanceof Closure && $verify($api, $argv[1]) === true, 'Additional ABI checks failed');
    echo "Additional ABI checks passed\n";
}
exit($failed ? 1 : 0);
