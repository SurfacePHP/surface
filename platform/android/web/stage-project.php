<?php

declare(strict_types=1);

require is_file(__DIR__ . '/../../cli.php') ? __DIR__ . '/../../cli.php' : __DIR__ . '/../../../scripts/build.php';
[, $project, $output, $stage, $id, $label] = $argv;
ensure((bool) preg_match('/^[A-Za-z]\w*(?:\.[A-Za-z]\w*)+$/D', $id), 'Invalid Android application ID');
ensure(!str_starts_with($output . '/', "$project/"), 'APK output must be outside project');
$path = getenv('SURFACE_WEB_CONFIG') ?: "$project/surface.web.json";
$config = is_file($path) ? readJson($path) : (object) ['mode' => 'web', 'public' => 'public', 'entry' => 'index.php'];
ensure($config->mode === 'web', 'Expected web mode');
ensure(
    !str_starts_with($config->public, '/') && !str_starts_with($config->entry, '/'),
    'Public and entry paths must be relative',
);
$public = realpath("$project/$config->public");
$entry = realpath("$public/$config->entry");
ensure(
    $public
    && str_starts_with("$public/", "$project/")
    && $entry
    && str_starts_with($entry, "$public/")
    && is_file($entry)
    && str_ends_with($entry, '.php'),
    'Expected PHP front controller within project',
);
$archive = "$stage/assets/project.zip";
$zip = new ZipArchive();
ensure($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Cannot create project archive');
$tree = new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS),
    static fn(SplFileInfo $item): bool => bundleFile($project, $item, true),
);
foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::SELF_FIRST) as $file) {
    $relative = substr($file->getPathname(), strlen($project) + 1);
    ensure(!$file->isLink(), "Project symlinks are unsupported: $relative");
    if ($file->isDir()) {
        ensure($zip->addEmptyDir($relative), "Cannot add directory: $relative");
    } elseif ($file->isFile()) {
        ensure($zip->addFile($file->getPathname(), $relative), "Cannot add file: $relative");
    } else {
        throw new RuntimeException("Unsupported file: $relative");
    }
}
ensure($zip->close(), 'Failed to write project archive');
writeJson("$stage/assets/config.json", [
    'public' => $public === $project ? '.' : substr($public, strlen($project) + 1),
    'entry' => substr($entry, strlen($public) + 1),
    'version' => hash_file('sha256', $archive),
]);
$label = htmlspecialchars($label, ENT_XML1 | ENT_QUOTES);
$target = getenv('SURFACE_ANDROID_UNSIGNED') === '1' ? 36 : 33;
$version = htmlspecialchars(getenv('SURFACE_ANDROID_VERSION_NAME') ?: '0.1.0', ENT_XML1 | ENT_QUOTES);
$code = getenv('SURFACE_ANDROID_VERSION_CODE');
if ($code === false) {
    $code = '1';
}
ensure(ctype_digit($code) && $code >= 1 && $code <= 2100000000, 'Invalid Android version code');
$code = (int) $code;
file_put_contents("$stage/AndroidManifest.xml", <<<XML
    <manifest xmlns:android="http://schemas.android.com/apk/res/android" package="$id" android:versionCode="$code" android:versionName="$version">
        <uses-sdk android:minSdkVersion="33" android:targetSdkVersion="$target"/>
        <uses-permission android:name="android.permission.INTERNET"/>
        <application android:label="$label" android:allowBackup="false" android:extractNativeLibs="true" android:networkSecurityConfig="@xml/network_security_config">
            <activity android:name="dev.surfacephp.web.WebActivity" android:exported="true" android:launchMode="singleTask"
                android:configChanges="orientation|screenSize|smallestScreenSize|screenLayout|keyboard|keyboardHidden|uiMode|assetsPaths" android:windowSoftInputMode="adjustResize">
                <intent-filter>
                    <action android:name="android.intent.action.MAIN"/>
                    <category android:name="android.intent.category.LAUNCHER"/>
                </intent-filter>
            </activity>
        </application>
    </manifest>
    XML);
