<?php

declare(strict_types=1);

require __DIR__ . '/jvm-fixtures.php';

$args = options(['sdk', 'zxing', 'source'], ['download']);
$sdk = $args['sdk'] ?? (getenv('ANDROID_HOME') ?: getenv('HOME') . '/Android/Sdk');
$zxing =
    $args['zxing']
    ?? (getenv('SURFACE_ZXING_JAR') ?: getenv('HOME') . '/.cache/surfacephp/android/zxing-core-3.5.3.jar');
$jar = $args[0];
$source = $args['source'] ?? ROOT . '/plugins';
$work = temporary(sys_get_temp_dir(), 'android-callbacks-');
try {
    if (isset($args['download']) && !file_exists($jar)) {
        run([PHP_BINARY, ROOT . '/scripts/rc-android-deps.php', '--android-json', "$work/deps"]);
        $stream = fopen($jar, 'xb');
        fwrite($stream, file_get_contents("$work/deps/android-json.jar"));
        fclose($stream);
    }
    ensure(
        hash_file('sha256', $jar) === ANDROID_JSON_PIN && hash_file('sha256', $zxing) === ZXING_PIN,
        'Unexpected JVM dependency',
    );
    $android = realpath("$sdk/platforms/android-36/android.jar");
    $sources = [realpath(ROOT . '/platform/android/SurfacePlugin.java')];
    foreach (JVM_PLUGINS as $package) {
        $files = preg_grep('/\.java$/D', iterator_to_array(filesIn("$source/$package/android")));
        sort($files);
        ensure($files !== [], "No Java sources: $package");
        array_push($sources, ...array_map('realpath', $files));
    }
    $checks = __DIR__ . '/AndroidCallbacks.java';
    $fixtures = __DIR__ . '/android.java.txt';
    javaInputs([__FILE__, __DIR__ . '/jvm-fixtures.php', $fixtures, $checks, $android, $zxing, $jar, ...$sources]);
    $javac = [
        'javac',
        '-J-Xmx224m',
        '-J-XX:ActiveProcessorCount=1',
        '-J-XX:+UseSerialGC',
        '--release',
        '8',
        '-d',
        $work,
    ];
    $deps = $android . PATH_SEPARATOR . realpath($zxing);
    javaTest([...$javac, '-classpath', $deps, ...$sources], 45, $work);
    $stubs = javaFixtures($fixtures, $work, <<<'JAVA'
        import java.util.*;
        import java.util.concurrent.*;
        import java.util.function.Consumer;
        import android.app.*;
        import android.content.*;
        import android.os.*;
        import android.net.Uri;
        import android.nfc.*;
        import android.content.pm.*;
        JAVA);
    ensure(count($stubs) === 31, 'Incomplete Android fixtures');
    $cp = implode(PATH_SEPARATOR, [$work, realpath($jar), $deps]);
    javaTest([...$javac, '-classpath', $cp, $checks, ...$stubs], 45, $work);
    javaTest(
        ['java', '-Xmx160m', '-XX:ActiveProcessorCount=1', '-XX:+UseSerialGC', '-ea', '-cp', $cp, 'AndroidCallbacks'],
        40,
        $work,
    );
} finally {
    removeTree($work);
}
