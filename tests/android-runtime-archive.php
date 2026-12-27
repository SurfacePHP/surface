<?php

declare(strict_types=1);

require __DIR__ . '/process.php';
require __DIR__ . '/android-libraries.php';

function archiveCommand(array $command, ?string $reject = null): void
{
    [$code, $out, $err] = testProcess($command, 240, check: false);
    ensure(
        $reject === null ? $code === 0 : $code !== 0 && str_contains($out . $err, $reject),
        "$command[0] exit $code, expected " . ($reject ?? 'success') . ': ' . substr($out . $err, -500),
    );
}

function addAssets(string $path, array $entries): void
{
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::CREATE) === true, "Cannot open $path");
    foreach ($entries as $name => $data) {
        $method = str_ends_with($name, '.png') ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE;
        ensure($zip->addFromString($name, $data, 0) && $zip->setCompressionName($name, $method, 1), "Cannot add $name");
    }
    ensure($zip->close(), "Cannot finish $path");
}

function childrenCpu(): float
{
    $usage = getrusage(1);
    return (
        $usage['ru_utime.tv_sec']
        + $usage['ru_stime.tv_sec']
        + (($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6)
    );
}

function testRuntimeArchive(array $args, string $work): void
{
    $sdk = getenv('ANDROID_SDK_ROOT') ?: getenv('ANDROID_HOME');
    $aapt = "$sdk/build-tools/36.0.0/aapt";
    $android = ROOT . '/platform/android';
    $php = $args['php'] ?? PHP_BINARY;
    $repeat = $args['repeat'] ?? '1';
    ensure(
        is_executable($aapt) && is_executable($args[0]) && preg_match('/^([1-9]|10)$/D', $repeat),
        'Check SDK, helper and --repeat',
    );
    $payload = [$php, "$android/apk-payload.php"];
    $apk = $args['source-apk'] ?? "$work/template.apk";
    if (!isset($args['source-apk'])) {
        $entries = [
            'classes.dex' => 'test dex',
            'assets/app/absent.txt' => 'template-only',
            'META-INF/TEMPLATE.SF' => 'template-only',
        ];
        foreach (RUNTIME_LIBS as $name) {
            $entries[$name] = str_repeat($name, 15000);
        }
        addAssets($apk, $entries);
    }
    $source = apkFile($apk);
    $expected = [];
    foreach (RUNTIME_LIBS as $name) {
        $expected[$name] = runtimeLibrary($source, $name);
    }
    $source->close();
    $legacy = "$work/unpacked";
    $packed = "$work/packed";
    $tool = "$packed/surface-android-libraries";
    foreach ([$legacy, $packed] as $folder) {
        mkdir($folder, 0700);
        if ($folder === $packed) {
            copy($args[0], $tool);
            chmod($tool, 0700);
        }
        archiveCommand([
            $php,
            "$android/export-template.php",
            $apk,
            $folder,
            '',
            "$android/AndroidManifest.xml",
            ...($folder === $packed ? [$tool] : []),
        ]);
    }
    $archive = "$packed/runtime.zip";
    ensure(templateRuntime($packed) === $expected, 'Runtime recompressed on export');
    $zip = apkFile($archive);
    $originalBytes = 0;
    foreach (RUNTIME_LIBS as $name) {
        $originalBytes += filesize("$legacy/$name");
        $stream = $zip->getStream($name);
        $hash = hash_init('sha256');
        ensure(
            hash_update_stream($hash, $stream) === filesize("$legacy/$name")
            && hash_final($hash) === hash_file('sha256', "$legacy/$name"),
            "Invalid runtime: $name",
        );
        fclose($stream);
    }
    $zip->close();
    $stage = "$work/Project Ω";
    directory("$stage/assets");
    file_put_contents("$stage/assets/surface-plugins.json", '{}');
    file_put_contents("$stage/assets/user.txt", 'Unicode Ω');
    file_put_contents(
        "$stage/AndroidManifest.xml",
        '<manifest xmlns:android="http://schemas.android.com/apk/res/android" package="dev.surfacephp.fixture">'
        . '<uses-permission android:name="android.permission.INTERNET"/><application/></manifest>',
    );
    $base = "$work/base.apk";
    $output = "$stage/unaligned.apk";
    archiveCommand([
        $aapt,
        'package',
        '-f',
        '-I',
        "$sdk/platforms/android-36/android.jar",
        '-M',
        "$stage/AndroidManifest.xml",
        '-A',
        "$stage/assets",
        '-F',
        $base,
    ]);
    addAssets($base, ['assets/UTF-8 Ω.png' => 'stored', 'assets/large.bin' => str_repeat('test asset', 1024)]);
    $zip = apkFile($base);
    $project = [];
    foreach (apkEntries($zip) as $name => $_) {
        $project[$name] = compressedMember($zip, $name);
    }
    $zip->close();
    for ($i = 0; $i < (int) $repeat; ++$i) {
        foreach ($i % 2 ? [$packed, $legacy] : [$legacy, $packed] as $template) {
            if (is_dir("$stage/lib")) {
                removeTree("$stage/lib");
            }
            foreach (['arm64-v8a', 'x86_64'] as $abi) {
                directory("$stage/lib/$abi");
                file_put_contents("$stage/lib/$abi/libsurface_plugin_fixture.so", 'separate library');
            }
            if ($template === $legacy) {
                foreach (RUNTIME_LIBS as $name) {
                    link("$legacy/$name", "$stage/$name");
                }
            }
            copy($base, $output);
            $before = childrenCpu();
            $start = hrtime(true);
            archiveCommand([...$payload, 'append', $stage, $template]);
            $seconds = round((hrtime(true) - $start) / 1e9, 4);
            $cpu = round(childrenCpu() - $before, 4);
            $timings[basename($template)][] = compact('seconds', 'cpu');
            clearstatcache(true, $output);
            $bytes[basename($template)] = filesize($output);
            archiveCommand([...$payload, 'verify', $stage, $template, $output, $aapt]);
            $zip = apkFile($output);
            ensure(
                $zip->getFromName('assets/UTF-8 Ω.png') === 'stored'
                && $zip->statName('assets/UTF-8 Ω.png')['comp_method'] === 0
                && !preg_grep('/(?:TEMPLATE\.SF|absent\.txt)$/D', array_keys(apkEntries($zip))),
                'Changed or leaked asset',
            );
            if ($template === $packed) {
                foreach ($project + $expected as $name => $data) {
                    ensure(compressedMember($zip, $name) === $data, "Recompressed during project build: $name");
                }
            }
            $zip->close();
        }
    }
    foreach ($timings as $name => $rows) {
        $times = array_column($rows, 'seconds');
        sort($times);
        $secondsMedian[$name] = ($times[intdiv(count($times), 2)] + $times[intdiv(count($times) - 1, 2)]) / 2;
    }
    echo
        json_encode(
            compact('timings', 'bytes', 'secondsMedian', 'originalBytes') + ['runtimeBytes' => filesize($archive)],
            JSON_THROW_ON_ERROR,
        ),
        "\n";
    if ($template === $legacy) {
        foreach (RUNTIME_LIBS as $name) {
            unlink("$stage/$name");
        }
        copy($base, $output);
        archiveCommand([...$payload, 'append', $stage, $packed]);
    }
    $index = "$packed/runtime.json";
    $saved = file_get_contents($index);
    $manifest = readJson($index);
    $first = RUNTIME_LIBS[0];
    $manifest->libraries->$first = str_repeat('a', 64);
    writeJson($index, $manifest);
    archiveCommand([...$payload, 'verify', $stage, $packed, $output, $aapt], 'Changed runtime');
    $append = [...$payload, 'append', $stage, $packed];
    unset($manifest->libraries->$first);
    writeJson($index, $manifest);
    archiveCommand($append, 'Incomplete Android runtime');
    file_put_contents($index, $saved);
    archiveCommand($append, 'Duplicate APK entry');
    copy($base, $output);
    file_put_contents("$stage/$first", 'invalid');
    archiveCommand($append, 'reserved Android runtime library');
    unlink("$stage/$first");
    addAssets($archive, ['assets/extra' => 'unexpected']);
    archiveCommand($append, 'Changed Android runtime archive');
    archiveCommand([$tool, '--append-runtime', $archive, $output], 'Unexpected runtime archive contents');
    echo "PASS: both ABIs, exact compressed bytes, staged plugin, asset preservation and six negative cases\n";
}

$work = temporary(sys_get_temp_dir(), 'surface-android-archive-');
try {
    testRuntimeArchive(options(['php', 'source-apk', 'repeat']), $work);
} finally {
    removeTree($work);
}
