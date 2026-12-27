<?php

declare(strict_types=1);

require_once __DIR__ . '/process.php';
require_once ROOT . '/scripts/rc-archive.php';

const RESOLVE_TASK = <<<'GRADLE'

    tasks.register('surfaceDependencies') {
        doLast {
            def rows = [:]
            [configurations.releaseRuntimeClasspath, configurations.releaseCompileClasspath].each { graph ->
                graph.resolvedConfiguration.resolvedArtifacts.each { artifact ->
                    def id = artifact.moduleVersion.id.toString() + '/' + artifact.file.name
                    def digest = java.security.MessageDigest.getInstance('SHA-256')
                    artifact.file.withInputStream { input ->
                        byte[] buffer = new byte[65536]
                        int n
                        while ((n = input.read(buffer)) != -1) digest.update(buffer, 0, n)
                    }
                    def hash = digest.digest().encodeHex().toString()
                    if (rows.containsKey(id) && rows[id] != hash) throw new GradleException("Conflicting artifact: $id")
                    rows[id] = hash
                }
            }
            file('resolved.json').text = groovy.json.JsonOutput.toJson(rows.sort())
        }
    }
    GRADLE;

function dependencyGraphs(array $catalogs): array
{
    $groups = $combined = $seen = [];
    $budget = new RcStream();
    foreach ($catalogs as $base) {
        foreach (readJson("$base/catalog.json")->packages as $package => $entry) {
            ensure(
                preg_match('~^surfacephp/([a-z0-9-]+)$~D', $package, $match)
                && !isset($seen[$package])
                && preg_match('/^\d+\.\d+\.\d+(?:-(?:beta|rc)\.[1-9]\d*)?$/D', $entry->version),
                'Invalid or duplicate package',
            );
            $seen[$package] = true;
            $name = $match[1];
            $file = "$base/packages/$name-$entry->version.zip";
            ensure($budget->digest($file) === $entry->sha256, "Wrong package checksum: $name");
            $zip = new ZipArchive();
            ensure($zip->open($file, ZipArchive::RDONLY) === true, "Invalid archive: $name");
            try {
                $data = json_decode($zip->getFromName('composer.json'), flags: JSON_THROW_ON_ERROR);
                ensure($data->name === $package && $data->version === $entry->version, 'Wrong package identity');
                $coords = $data->extra->surfacephp->android->maven ?? [];
            } finally {
                $zip->close();
            }
            ensure(is_array($coords) && array_is_list($coords), 'Expected Maven list');
            foreach ($coords as $coordinate) {
                ensure(
                    preg_match('/^[\w.-]+:[\w.-]+:\d[\w.-]*$/D', $coordinate) && !str_contains($coordinate, '..'),
                    'Expected a pinned coordinate',
                );
                $combined[$coordinate] = true;
            }
            if ($coords) {
                sort($coords, SORT_STRING);
                $groups[implode(',', $coords)][] = $name;
            }
        }
    }
    if ($combined) {
        ksort($combined);
        $groups[implode(',', array_keys($combined))][] = 'combined';
    }
    $graphs = [];
    foreach ($groups as $key => $names) {
        sort($names, SORT_STRING);
        $graphs[implode(',', $names)] = explode(',', $key);
    }
    return $graphs;
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
$command = $argv;
$catalogs = [];
$flags = [$argv[0]];
for ($i = 1; $i < count($argv); ++$i) {
    if ($argv[$i] === '--verify') {
        $flags[] = $argv[$i];
        $flags[] = $argv[++$i];
    } elseif (str_starts_with($argv[$i], '-')) {
        $flags[] = $argv[$i];
    } else {
        $catalogs[] = $argv[$i];
    }
}
$argv = $flags;
$args = options(['verify'], ['download']);
ensure(
    count($catalogs) >= 3 && getenv('GRADLE_USER_HOME'),
    'Supply SDK, report, catalog(s) and isolated GRADLE_USER_HOME',
);
[$sdk, $path] = array_splice($catalogs, 0, 2);
ensure(!file_exists($path) && !is_link($path), 'Choose a new report path');
$graphs = dependencyGraphs($catalogs);
ensure($graphs !== [], 'No Android dependency graphs');
$reference = isset($args['verify']) ? (array) readJson($args['verify'])->graphs : null;
if ($reference !== null) {
    ensure(
        !array_diff_key($reference, $graphs) && !array_diff_key($graphs, $reference),
        'Dependency graph selection changed',
    );
}
$gradle = getenv('GRADLE') ?: 'gradle';
$script = file_get_contents("$sdk/android/libraries.gradle");
$report = compact('command')
+ [
    'host' => strtolower(PHP_OS_FAMILY),
    'runner' => hash_file('sha256', __FILE__),
    'build' => hash('sha256', $script),
    'graphs' => [],
];
$work = temporary(sys_get_temp_dir(), 'surface-deps-');
try {
    $env =
        ['HOME' => $work, 'LANG' => 'C.UTF-8']
        + array_intersect_key(getenv(), array_flip([
            'ANDROID_HOME',
            'JAVA_HOME',
            'PATH',
            'GRADLE_USER_HOME',
            'TMPDIR',
        ]));
    file_put_contents("$work/build.gradle", $script . RESOLVE_TASK);
    file_put_contents("$work/settings.gradle", "rootProject.name = 'surface'\n");
    file_put_contents("$work/gradle.properties", "android.useAndroidX=true\n");
    file_put_contents("$work/AndroidManifest.xml", '<manifest><application/></manifest>');
    $report['gradle'] = trim(testProcess([$gradle, '--version'], 60, $work, $env)[1]);
    ensure(preg_match('/^Gradle 8\.14\.5\s*$/m', $report['gradle']) === 1, 'Use Gradle 8.14.5');
    $cmd = [
        $gradle,
        '--max-workers=1',
        '--no-daemon',
        '-Dorg.gradle.jvmargs=-Xmx1100m -XX:ActiveProcessorCount=1',
        ...(isset($args['download']) ? [] : ['--offline']),
        '-PsurfaceId=org.example.test',
        'surfaceDependencies',
    ];
    $stream = fopen($path, 'xb');
    foreach ($graphs as $label => $coordinates) {
        $item = compact('coordinates') + ['status' => 'FAIL'];
        writeJson("$work/maven.json", $coordinates);
        if (is_file("$work/resolved.json")) {
            unlink("$work/resolved.json");
        }
        try {
            testProcess($cmd, 480, $work, $env);
            $artifacts = (array) readJson("$work/resolved.json");
            ksort($artifacts);
            ensure(
                $artifacts && array_all($artifacts, fn($hash) => preg_match('/^[a-f0-9]{64}$/D', $hash)),
                'Invalid resolved hashes',
            );
            $item['artifacts'] = $artifacts;
            if ($reference !== null) {
                $previous = $reference[$label];
                $pins = (array) $previous->artifacts;
                ksort($pins);
                ensure(
                    $previous->status === 'PASS' && $previous->coordinates === $coordinates && $pins === $artifacts,
                    'Artifact hash or selection changed',
                );
            }
            $item['status'] = 'PASS';
        } catch (RuntimeException $error) {
            $item['reason'] = $error->getMessage();
        }
        $report['graphs'][$label] = $item;
        $json = testReportJson($report);
        rewind($stream);
        ensure(
            ftruncate($stream, 0) && fwrite($stream, $json) === strlen($json) && fflush($stream),
            'Incomplete dependency report',
        );
        echo "$label {$item['status']} ", count($item['artifacts'] ?? []), "\n";
    }
    fclose($stream);
} finally {
    removeTree($work);
}
exit((int) in_array('FAIL', array_column($report['graphs'], 'status'), true));
