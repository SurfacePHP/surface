<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/cli.php';

function abiCommand(string $script, string $file, string $name): array
{
    $extension = PHP_OS_FAMILY === 'Windows' ? 'php_ffi.dll' : 'ffi.so';
    $load = !extension_loaded('ffi') && is_file(ini_get('extension_dir') . DIRECTORY_SEPARATOR . $extension);
    return [PHP_BINARY, ...($load ? ['-d', "extension=$extension"] : []), '-d', 'ffi.enable=1', $script, $file, $name];
}

function nativeLibrary(string $file, string $name): Closure
{
    ensure(is_file($file) && !is_link($file), "Missing library: $name");
    // @mago-expect lint:no-ffi -- The isolated ABI test loads the library under test.
    $lib = FFI::cdef(<<<'C'
        const char *surface_plugin_id(void);
        unsigned int surface_plugin_abi_version(void);
        char *surface_plugin_call(const char *operation, const char *payload);
        void surface_plugin_free(char *result);
        C, realpath($file));
    ensure($lib->surface_plugin_id() === $name && $lib->surface_plugin_abi_version() === 1, "Mismatched plugin: $name");
    return static function (string $op, string $payload) use ($lib): array {
        $ptr = $lib->surface_plugin_call($op, $payload);
        // @mago-expect lint:no-ffi -- Check the returned native pointer before reading it.
        ensure($ptr !== null && !FFI::isNull($ptr), 'Missing ABI response');
        try {
            // @mago-expect lint:no-ffi -- Copy the response before releasing the native buffer.
            return json_decode(FFI::string($ptr), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            $lib->surface_plugin_free($ptr);
        }
    };
}

function abiError(array $result): void
{
    ensure(
        count($result) === 2
        && $result['ok'] === false
        && is_string($result['error'])
        && trim($result['error']) !== ''
        && !preg_match('/panic|busy|timed out|interrupted/i', $result['error']),
        'Expected a structured error',
    );
}

if (realpath($argv[0]) === __FILE__) {
    $call = nativeLibrary($argv[1], $argv[2]);
    $seen = [];
    foreach (['{}', '{', '{}', '{}'] as $payload) {
        $result = $call('acceptanceUnknownOperation', $payload);
        if ($payload === '{}' && $result['ok'] === true) {
            $handle = $result['value']['request'];
            ensure(is_string($handle) && $handle !== '' && !isset($seen[$handle]), 'Invalid or reused handle');
            $seen[$handle] = true;
            abiError($call('poll', '{"request":"invalid-handle"}'));
            $request = json_encode(['request' => $handle], JSON_THROW_ON_ERROR);
            $deadline = hrtime(true) + 5_000_000_000;
            while (($result = $call('poll', $request)) === ['ok' => true, 'value' => ['done' => false]]) {
                ensure(hrtime(true) < $deadline, 'Unresolved native request');
                usleep(10000);
            }
            $repeated = $call('poll', $request);
            abiError($repeated);
            ensure($result != $repeated, 'Stale request');
        }
        abiError($result);
    }
    echo "$argv[2] ABI 1, unknown operation, malformed JSON, repeated requests and frees passed\n";
}
