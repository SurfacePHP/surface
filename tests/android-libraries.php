<?php

declare(strict_types=1);

require_once __DIR__ . '/../scripts/android-version.php';

const RUNTIME_LIBS = [
    'lib/arm64-v8a/libnsh.so',
    'lib/arm64-v8a/libphp.so',
    'lib/x86_64/libnsh.so',
    'lib/x86_64/libphp.so',
];

function androidSettings(string $version): array
{
    return [
        'SURFACE_ANDROID_VERSION_NAME' => $version,
        'SURFACE_ANDROID_VERSION_CODE' => (string) androidVersionCode($version),
        'SURFACE_GRADLE_OFFLINE' => '1',
        'SURFACE_GRADLE_WORKERS' => '1',
        'JAVA_TOOL_OPTIONS' => '-XX:ActiveProcessorCount=1 -XX:+UseSerialGC',
        'GRADLE_OPTS' => '-Dorg.gradle.daemon=false -Dorg.gradle.jvmargs=-Xmx1750m',
    ];
}

function verifyBadging(string $dump, array $env): array
{
    $line = explode("\n", $dump, 2)[0];
    $version = $env['SURFACE_ANDROID_VERSION_NAME'];
    $code = $env['SURFACE_ANDROID_VERSION_CODE'];
    ensure(str_starts_with($line, 'package: '), 'Missing APK metadata');
    foreach ([
        'name' => $env['SURFACE_ANDROID_APP_ID'],
        'versionName' => $version,
        'versionCode' => $code,
    ] as $k => $v) {
        ensure(in_array("$k='$v'", explode(' ', $line), true), "Wrong APK $k");
    }
    return ['versionName' => $version, 'versionCode' => (int) $code];
}

function apkEntries(ZipArchive $apk): array
{
    $entries = [];
    for ($i = 0; $i < $apk->numFiles; ++$i) {
        $name = $apk->getNameIndex($i);
        ensure(!isset($entries[$name]), "Duplicate APK file: $name");
        $entries[$name] = $i;
    }
    return $entries;
}

function androidReceipt(string $apk, string $package): object
{
    $report = readJson(dirname($apk) . '/results.json');
    $name = pathinfo($apk, PATHINFO_FILENAME);
    if (isset($report->android, $report->app)) {
        ensure($report->name === $name, 'Unexpected single-project APK');
        $item = $report;
        $item->id = $report->app;
        $item->apkSha256 = $report->android;
    } else {
        $item = ($report->cases ?? $report)->$name;
        ensure($item->status === 'PASS', 'Missing successful build');
    }
    ensure(
        $item->id === $package
        && hash_file('sha256', $apk) === $item->apkSha256
        && androidVersionCode($item->versionName) === $item->versionCode,
        'APK differs from build receipt',
    );
    return $item;
}

function verifyInstalledVersion(string $dump, object $build): array
{
    preg_match_all('/^[ \t]*Package \[([^\]]+)\]/m', $dump, $ids);
    preg_match_all('/^[ \t]*versionName=(\S+)/m', $dump, $names);
    preg_match_all('/^[ \t]*versionCode=(\d+)(?=\s|$)/m', $dump, $codes);
    ensure(
        $ids[1] === [$build->id] && count($names[1]) === 1 && count($codes[1]) === 1,
        'Missing or ambiguous installed package',
    );
    $versionName = $names[1][0];
    $versionCode = (int) $codes[1][0];
    $versionPinned = property_exists($build, 'versionName') || property_exists($build, 'versionCode');
    ensure(
        !$versionPinned
        || ($build->versionName ?? null) === $versionName
        && ($build->versionCode ?? null) === $versionCode
        && (string) androidVersionCode($versionName) === $codes[1][0],
        'Installed package differs from verified APK',
    );
    return compact('versionName', 'versionCode', 'versionPinned');
}

function apkFile(string $file): ZipArchive
{
    $apk = new ZipArchive();
    ensure($apk->open($file, ZipArchive::RDONLY) === true, "Cannot read archive: $file");
    return $apk;
}

function dexClasses(string $data): Generator
{
    $size = strlen($data);
    $word = static fn(int $offset): int => unpack('V', $data, $offset)[1];
    ensure(
        $size >= 112
        && preg_match('/^dex\n0(3[5-9]|40)\x00/', $data)
        && $word(32) === $size
        && $word(36) === 112
        && $word(40) === 0x12345678,
        'Invalid DEX header',
    );
    foreach ([56 => 4, 64 => 4, 96 => 32] as $offset => $stride) {
        $base = $word($offset + 4);
        $count = $word($offset);
        ensure(($base + ($count * $stride)) <= $size && (!$count || $base >= 112), 'Invalid DEX table');
    }
    for ($i = 0; $i < $word(96); ++$i) {
        $type = $word($word(100) + (32 * $i));
        ensure($type < $word(64), 'Invalid DEX type');
        $index = $word($word(68) + (4 * $type));
        ensure($index < $word(56), 'Invalid DEX descriptor');
        $start = $word($word(60) + (4 * $index));
        $end = min($start + 5, $size);
        while ($start < $end && ord($data[$start]) >= 128) {
            ++$start;
        }
        ensure($start < $end, 'Invalid DEX string length');
        $stop = strpos($data, "\0", ++$start);
        ensure($stop !== false && $stop > $start, 'Truncated DEX descriptor');
        yield substr($data, $start, $stop - $start);
    }
}

function compressedMember(ZipArchive $zip, string $name): array
{
    $info = $zip->statName($name);
    ensure($info !== false, "Missing archive entry: $name");
    $data = $zip->getFromName($name, 0, ZipArchive::FL_COMPRESSED);
    ensure($data !== false && strlen($data) === $info['comp_size'], "Truncated archive entry: $name");
    return ['bytes' => strlen($data), 'method' => $info['comp_method'], 'sha256' => hash('sha256', $data)];
}

function runtimeLibrary(ZipArchive $zip, string $name): array
{
    ensure(($zip->statName($name)['size'] ?? 0) > 0, "Missing library: $name");
    return compressedMember($zip, $name);
}

function verifyDex(ZipArchive $apk, array $classes, ?bool $scanner = null): int
{
    $wanted = [];
    foreach ([
        'dev.surfacephp.app.SurfacePlugin',
        'dev.surfacephp.app.SurfacePlugin$WindowProtection',
        ...$classes,
    ] as $class) {
        $wanted['L' . str_replace('.', '/', $class) . ';'] = 1;
    }
    $reader = 'Lcom/google/zxing/MultiFormatReader;';
    if ($scanner !== null) {
        $wanted[$reader] = (int) $scanner;
    }
    $found = array_fill_keys(array_keys($wanted), 0);
    $entries = apkEntries($apk);
    $dex = preg_grep('/^classes\d*\.dex$/D', array_keys($entries));
    ensure($dex !== [], 'Missing DEX');
    for ($i = 1; $i <= count($dex); ++$i) {
        $file = $i === 1 ? 'classes.dex' : "classes$i.dex";
        ensure(isset($entries[$file]), 'Non-contiguous DEX files');
        $data = $apk->getFromName($file);
        ensure($scanner !== false || !str_contains($data, $reader), 'Unexpected barcode scanner');
        foreach (dexClasses($data) as $name) {
            if (isset($found[$name])) {
                ++$found[$name];
            }
        }
        unset($data);
    }
    ensure($found === $wanted, 'Missing or duplicate class definition');
    return count($dex);
}

function templateRuntime(string $template): array
{
    $archive = "$template/runtime.zip";
    $index = "$template/runtime.json";
    if (!file_exists($archive) && !file_exists($index)) {
        foreach (RUNTIME_LIBS as $name) {
            ensure(is_file("$template/$name"), "Missing template library: $name");
        }
        return [];
    }
    $meta = readJson($index);
    $zip = apkFile($archive);
    ensure(
        !file_exists("$template/lib")
        && count(apkEntries($zip)) === 4
        && hash_file('sha256', $archive) === $meta->sha256
        && count((array) $meta->libraries) === 4,
        'Changed runtime template',
    );
    $expected = [];
    foreach (RUNTIME_LIBS as $name) {
        ensure(isset($meta->libraries->$name), "Missing library pin: $name");
        $expected[$name] = runtimeLibrary($zip, $name);
    }
    return $expected;
}

function verifyRuntime(ZipArchive $apk, array $expected): ?string
{
    if (!$expected) {
        return null;
    }
    apkEntries($apk);
    foreach (RUNTIME_LIBS as $name) {
        ensure(runtimeLibrary($apk, $name) === $expected[$name], "Changed payload: $name");
    }
    return androidRuntimeDigest($expected);
}

function androidRuntimeDigest(array $expected): string
{
    ensure(array_keys($expected) === RUNTIME_LIBS, 'Incomplete Android runtime');
    // Preserve the canonical, space-separated fingerprint of older build receipts.
    $json = json_encode($expected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    return hash('sha256', str_replace([',', ':'], [', ', ': '], $json));
}

if (realpath($argv[0]) === __FILE__) {
    $apk = apkFile($argv[1]);
    $count = verifyDex($apk, ['example.Value', 'example.Label', 'example.Extra', 'example.Fixture'], false);
    $hash = verifyRuntime($apk, templateRuntime($argv[2]));
    echo
        "Verified one definition per host and plugin class across $count DEX files; runtime: ", $hash ?? 'legacy', "\n";
}
