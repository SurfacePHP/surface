<?php

declare(strict_types=1);

require_once __DIR__ . '/../../scripts/build.php';
const TARGETS = ['arm64-v8a' => 'aarch64-linux-android', 'x86_64' => 'x86_64-linux-android'];

define('TOOLCHAIN', getenv('ANDROID_NDK_HOME') . '/toolchains/llvm/prebuilt/linux-x86_64');

function dependencies(string $elf): array
{
    preg_match_all('/\(NEEDED\).*\[(.*?)\]/', $elf, $matches);
    return array_unique($matches[1]);
}

function stubs(string $abi): string
{
    return TOOLCHAIN . '/sysroot/usr/lib/' . TARGETS[$abi] . '/33';
}

function verifyEmbeddedPhp(string $abi, string $file, array $needed): void
{
    ensure(in_array('libz.so', $needed, true), "$abi: missing public Android zlib");
    foreach ($needed as $library) {
        ensure(!preg_match('/^lib(ssl|crypto|zip)\b/', $library), "$abi: expected static linkage for $library");
    }
    // The target cannot run on the host. PHP's registration strings and version
    // constants survive stripping even when the module entries are hidden.
    $required = ["8.5.12\0", "ZipArchive\0", "1.12.1\0", "openssl_encrypt\0", 'OpenSSL 3.5.10 ', "gzencode\0"];
    $input = fopen($file, 'rb');
    $tail = '';
    while ($required && !feof($input)) {
        $chunk = fread($input, 65536);
        ensure($chunk !== false && ($chunk !== '' || feof($input)), "Cannot read $file");
        $data = $tail . $chunk;
        $required = array_filter($required, static fn($value) => !str_contains($data, $value));
        $tail = substr($data, -32);
    }
    fclose($input);
    ensure(!$required, "$abi: rebuild embedded PHP; missing " . implode(', ', array_map('trim', $required)));
}

function verifySymbols(string $abi, string $file, bool $embedded): void
{
    $needed = dependencies(output([TOOLCHAIN . '/bin/llvm-readelf', '-d', $file]));
    if ($embedded) {
        verifyEmbeddedPhp($abi, $file, $needed);
    }
    $nm = TOOLCHAIN . '/bin/llvm-nm';
    $definitions = [];
    foreach ($needed as $name) {
        $stub = stubs($abi) . "/$name";
        ensure(is_file($stub), "Unexpected PHP dependency: $name");
        preg_match_all('/(\S+)$/m', output([$nm, '-D', '--defined-only', $stub]), $symbols);
        foreach ($symbols[1] as $symbol) {
            $definitions[str_replace('@@', '@', $symbol)] = true;
            $definitions[explode('@@', $symbol)[0]] = true;
        }
    }
    preg_match_all('/^\s*U\s+(\S+)$/m', output([$nm, '-D', '--undefined-only', $file]), $symbols);
    $imports = array_unique($symbols[1]);
    $missing = array_diff($imports, array_keys($definitions));
    ensure(!$missing, "$abi: unresolved strong symbols: " . implode(', ', $missing));
    echo "$abi: all " . count($imports) . " strong PHP imports resolve against Android API 33 stubs\n";
}

if (realpath($argv[0]) === __FILE__) {
    // The WebView host uses a separate CLI profile.
    verifySymbols($argv[1], $argv[2], embedded: basename($argv[2]) === 'libphp.so');
}
