<?php

declare(strict_types=1);

require __DIR__ . '/verify-php-symbols.php';
$apk = new ZipArchive();
ensure($apk->open($argv[1], ZipArchive::CHECKCONS) === true, 'Corrupt APK');
foreach ([
    'AndroidManifest.xml',
    'classes.dex',
    'assets/PHP-LICENSE',
    'assets/OPENSSL-LICENSE',
    'assets/LIBZIP-LICENSE',
    'assets/MOZILLA-CA-LICENSE',
    'assets/surface-app/cacert.crt',
    'assets/surface-app/app/main.php',
    'assets/surface-app/autoload.php',
    'assets/surface-app/src/App.php',
    'assets/surface-app/vendor/autoload.php',
] as $name) {
    ensure(($apk->statName($name)['size'] ?? 0) > 0, "Missing or empty APK file: $name");
}
if (isset($argv[2])) {
    $sdk = getenv('ANDROID_SDK_ROOT') ?: getenv('ANDROID_HOME') ?: getenv('HOME') . '/Android/Sdk';
    run([
        PHP_BINARY,
        __DIR__ . '/apk-payload.php',
        'verify',
        $argv[2],
        $argv[2] . '/dex',
        $argv[1],
        "$sdk/build-tools/36.0.0/aapt",
    ]);
}
/** Check every byte while extracting at most one ELF at a time. */
function verifyMember(ZipArchive $apk, int $index, ?string $destination = null): void
{
    $item = $apk->statIndex($index);
    $name = $item['name'];
    $input = $apk->getStreamIndex($index);
    ensure(is_resource($input), "Cannot open APK member: $name");
    $output = $destination === null ? null : fopen($destination, 'xb');
    $crc = hash_init('crc32b');
    $ca = $name === 'assets/surface-app/cacert.crt' ? hash_init('sha256') : null;
    $bytes = 0;
    try {
        while (!feof($input)) {
            $chunk = fread($input, 65536);
            ensure($chunk !== false && ($chunk !== '' || feof($input)), "Cannot read: $name");
            $bytes += strlen($chunk);
            hash_update($crc, $chunk);
            if ($ca !== null) {
                hash_update($ca, $chunk);
            }
            if ($output !== null) {
                ensure(fwrite($output, $chunk) === strlen($chunk), "Cannot extract: $name");
            }
        }
    } finally {
        fclose($input);
        if (is_resource($output)) {
            fclose($output);
        }
    }
    ensure($bytes === $item['size'] && hash_final($crc) === sprintf('%08x', $item['crc']), "Corrupt: $name");
    if ($ca !== null) {
        ensure(
            hash_final($ca) === 'e356a5219f234da64b8589947e3a6f1ed9fc0906358c8d354d804bf3c0ff2f12',
            'Invalid Android TLS CA bundle',
        );
    }
}

$libraries = $names = [];
for ($i = 0; $i < $apk->numFiles; ++$i) {
    $name = $apk->getNameIndex($i);
    ensure(!isset($names[$name]), "Duplicate APK member: $name");
    $names[$name] = true;
    if (preg_match('~^lib/([^/]+)/([^/]+\.so)$~D', $name, $match)) {
        ensure(isset(TARGETS[$match[1]]), "Unexpected ABI: $name");
        $libraries[$match[1]][$match[2]] = $i;
    } else {
        verifyMember($apk, $i);
    }
}
ensure((bool) $libraries, 'No native libraries');
$temp = temporary(sys_get_temp_dir(), 'surface-elf-');
try {
    foreach ($libraries as $abi => $files) {
        ensure(isset($files['libnsh.so'], $files['libphp.so']), "Missing runtime for $abi");
        foreach ($files as $lib => $index) {
            $entry = $apk->getNameIndex($index);
            $path = "$temp/library.so";
            verifyMember($apk, $index, $path);
            $elf = output([TOOLCHAIN . '/bin/llvm-readelf', '-h', '-d', '--dyn-syms', '--wide', $path]);
            ensure(
                str_contains($elf, $abi === 'arm64-v8a' ? 'AArch64' : 'Advanced Micro Devices X86-64'),
                "Wrong ELF architecture for $entry",
            );
            $needed = dependencies($elf);
            foreach ($needed as $name) {
                ensure(isset($files[$name]) || is_file(stubs($abi) . "/$name"), "$entry missing $name");
            }
            if ($lib === 'libnsh.so') {
                ensure(in_array('libphp.so', $needed, true), "$entry does not link libphp.so");
                foreach ([
                    'JNI_OnLoad',
                    'Java_com_longbridge_nsh_Native_create',
                    'Java_dev_surfacephp_app_SurfaceActivity_nativeInstallPluginHost',
                    'Java_dev_surfacephp_app_SurfaceActivity_startSurface',
                ] as $symbol) {
                    ensure(str_contains($elf, $symbol), "$entry missing $symbol");
                }
            } elseif ($lib === 'libphp.so') {
                ensure((bool) preg_match('/\(SONAME\).*\[libphp\.so\]/', $elf), 'Invalid SONAME');
                verifySymbols($abi, $path, embedded: true);
            }
            echo "$entry: DT_NEEDED " . implode(', ', $needed) . "\n";
            unlink($path);
        }
    }
} finally {
    removeTree($temp);
}
