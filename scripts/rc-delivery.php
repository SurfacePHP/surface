<?php

declare(strict_types=1);

require_once __DIR__ . '/rc-installed.php';
require_once __DIR__ . '/rc-artifacts.php';
require_once __DIR__ . '/rc-desktop.php';
require_once ROOT . '/platform/macos/stage-ios.php';

const RC_TARGETS = ['linux-x64' => 'linux-sdk', 'windows-x64' => 'windows-sdk', 'macos-arm64' => 'macos-native-smoke'];
const RC_STUDIO_URL = 'https://github.com/SurfacePHP/surface/releases/download/v';
const RC_STUDIO_TEMPLATE = 'f9614fd4649bb263e47531ae702de39cd794617061d90563b1e417422cf2ec61';
const RC_EXECUTABLES = [
    'linux-x64' => ['surface', 'surface.bin', 'surface-core.bin', 'surface-native.bin', 'surface-web.bin',
        'php.bin', 'surface-watch', 'app-launcher.sh', 'android/build-apk.sh', 'android/surface-android-libraries'],
    'macos-arm64' => ['surface', 'surface-core.bin', 'Surface.app/Contents/MacOS/php',
        'Surface.app/Contents/MacOS/surface.bin', 'Surface.app/Contents/MacOS/surface'],
    'windows-x64' => [],
];

function rcReleaseName(string $name): void
{
    checkSourceName($name);
    ensure(rcPath($name) === $name && !preg_match('~(?:^|/)(?:\.env(?:\.[^/]*)?|\.git|\.surface|node_modules|auth\.json|'
        . 'google-services\.json|GoogleService-Info\.plist|id_(?:rsa|ed25519)|'
        . '[^/]*\.(?:key|pem|jks|keystore|pfx|p8|p12|mobileprovision|apk|aab|ipa|log))(?=/|$)~iD', $name),
        "Unexpected release entry: $name");
}

function rcReleaseFiles(string $folder): array
{
    ensure(is_dir($folder) && !is_link($folder), 'Expected a plain release directory');
    $iterator = new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($iterator, RecursiveIteratorIterator::SELF_FIRST) as $file) {
        rcReleaseName(substr($file->getPathname(), strlen($folder) + 1));
    }
    return rcInventory($folder, new RcStream());
}

function rcCheckParents(array $names): void
{
    foreach ($names as $name => $_) {
        for ($parent = dirname((string) $name); $parent !== '.'; $parent = dirname($parent)) {
            ensure(!isset($names[$parent]), "File used as directory: $parent");
        }
    }
}

function rcArchiveFiles(ZipArchive $zip): array
{
    $budget = new RcStream();
    $entries = $seen = [];
    $total = 0;
    foreach (rcZipMembers($zip) as $name => [$i, $mode, $size, $directory]) {
        rcReleaseName($name);
        $key = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
        ensure(!$directory && !($mode & 07000) && !isset($seen[$key]) && !preg_match(
            '~^(plugins|packages)/|(?:^|/)(?:lib)?surface_plugin_\w+\.(?:so|dylib|dll)$~iD', $name), "Unexpected SDK entry: $name");
        $seen[$key] = true;
        $total += $size;
        $entries[$name] = rcZipDigest($zip, $i, $budget);
    }
    rcCheckParents($seen);
    ksort($entries, SORT_STRING);
    return [$entries, $total];
}

function rcStudioTemplate(string $data, string $version, string $pin = RC_STUDIO_TEMPLATE): void
{
    $url = RC_STUDIO_URL . $version;
    ensure(substr_count($data, "$url\n") === 1 && substr_count($data, RC_STUDIO_URL) === 1
        && hash('sha256', str_replace($url, RC_STUDIO_URL . '0.6.0', $data)) === $pin, 'Unexpected Studio URL, verifier or build template');
}

function rcSourceMap(string $target): array
{
    ensure(isset(RC_TARGETS[$target]), 'Unknown candidate target');
    $map = ['templates/app.php' => 'templates/app.php'];
    foreach (['cli', 'plugins', 'local-plugins', 'mobile', 'watch-project', 'update-sdk', 'studio',
        'preview-server', 'preview-worker', 'plugin', 'build'] as $name) {
        $map["$name.php"] = "scripts/$name.php";
    }
    if ($target === 'linux-x64') {
        $map += ['surface' => 'scripts/surface-cli.sh', 'sdk/web-router.php' => 'runtime/web-router.php'];
        foreach (['app-launcher.sh', 'project.php', 'android-release.php', 'android-release.sh'] as $name) {
            $map[$name] = "scripts/$name";
        }
        foreach (['appimage-flatpak/package.sh', 'appimage-flatpak/apprun.sh', 'appimage-flatpak/flatpak-launcher.sh',
            'appimage-flatpak/surface.svg', 'deb-rpm/package.sh', 'pacman/package.sh'] as $name) {
            $map["linux/$name"] = "platform/linux/$name";
        }
    } elseif ($target === 'windows-x64') {
        foreach (['surface.cmd', 'surface.ps1', 'windows-php.ps1', 'php.ini', 'windows-build.php', 'sign.ps1', 'package.ps1'] as $name) {
            $map[$name] = "platform/windows/$name";
        }
    } else {
        $map += ['surface' => 'platform/macos/surface.sh', 'package.php' => 'platform/macos/package.php',
            'build-ios.sh' => 'platform/macos/build-ios.sh'];
    }
    $prefix = $target === 'macos-arm64' ? 'Surface.app/Contents/Resources/sdk/' : 'sdk/';
    $map[$prefix . 'autoload.php'] = 'autoload.php';
    foreach (filesIn(ROOT . '/src') as $name => $file) {
        if (str_ends_with($name, '.php') && !in_array(basename($name), ['Container.php', 'ContainerException.php', 'ContainerNotFoundException.php'], true)) {
            $map[$prefix . "src/$name"] = "src/$name";
        }
    }
    return $map;
}

function rcBuilder(string $archive, array $expected): void
{
    ensure(isset($expected['platform/apple/archive-ipa.sh']), 'Missing IPA archiver');
    $stream = gzopen($archive, 'rb');
    $budget = new RcStream();
    try {
        $zero = str_repeat("\0", 512);
        while (($header = readTar($stream, 512)) !== $zero) {
            $name = rtrim(substr($header, 0, 100), "\0");
            $size = tarOctal(substr($header, 124, 12));
            $mode = str_ends_with($name, '.sh') ? 0755 : 0644;
            ensure(isset($expected[$name]) && $header[156] === '0' && trim(substr($header, 345, 155), "\0") === ''
                && tarOctal(substr($header, 100, 8)) === $mode && $size === filesize($expected[$name])
                && tarOctal(substr($header, 148, 8)) === array_sum(unpack('C*', substr_replace($header, '        ', 148, 8))),
                "Unexpected iOS builder entry: $name");
            $hash = hash_init('sha256');
            for ($left = $size; $left > 0; $left -= $length) {
                $length = min(65536, $left);
                hash_update($hash, readTar($stream, $length));
                $budget->pace($length);
            }
            ensure(hash_final($hash) === hash_file('sha256', $expected[$name])
                && trim(readTar($stream, (512 - $size % 512) % 512), "\0") === '', "Changed iOS builder source: $name");
            unset($expected[$name]);
        }
        ensure(!$expected && readTar($stream, 512) === $zero && gzread($stream, 1) === '' && gzeof($stream), 'Incomplete or extended iOS builder');
    } finally {
        gzclose($stream);
    }
}

function verifySdkChannel(ZipArchive $zip, ?string $integration): void
{
    $marker = $zip->getFromName('integration-commit');
    if ($integration === null) {
        ensure($marker === false, 'Integration SDK cannot be released');
    } else {
        ensure(preg_match('/^[a-f0-9]{40}$/D', $integration) && $marker === "$integration\n", 'Different integration SDK');
    }
}

function rcSdkContents(string $sdk, string $target, object $pins, string $catalog, ?string $integration = null): array
{
    $zip = apkFile($sdk);
    verifySdkChannel($zip, $integration);
    [$entries, $bytes] = rcArchiveFiles($zip);
    checkSourceZip($sdk, pace: (new RcStream())->pace(...));
    foreach (['sdk-version' => $pins->sdk, 'studio/studio-version' => $pins->sdk, 'studio/component-version' => $pins->studio,
        'catalog.sha256' => $catalog, 'studio/studio-revision' => trim(file_get_contents(__DIR__ . '/studio-revision'))] as $name => $value) {
        ensure(trim($zip->getFromName($name)) === $value, "Wrong SDK pin: $name");
    }
    foreach (RC_EXECUTABLES[$target] as $name) {
        ensure($zip->getExternalAttributesName($name, $os, $attrs) && (($attrs >> 16) & 0100), "Missing executable permission: $name");
    }
    if ($target === 'windows-x64') {
        foreach (['surface-core.exe', 'surface-native.exe', 'surface-app.exe', 'php.exe', 'php8.dll', 'surface-pack.exe',
            'surface-setup.exe', 'ext/php_mbstring.dll', 'ext/php_pdo_sqlite.dll'] as $name) {
            ensure($zip->getFromName($name, 2) === 'MZ', "Missing Windows executable: $name");
        }
    }
    foreach ([
        'composer.phar' => '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec',
        'studio/src/Release.php' => 'e4ed9e9743ce64e1ec55d4c03935b50a1a604d20bc39eed10d632499f91940a0',
        'studio/src/Workspace.php' => '4bf0795c3e0d0e440e36035371de40444a6dd854ca0330f96dac52517d2fbe19',
        'studio/src/Home.php' => 'd4888ece596f335bbac71a8f1e17d5be96d9baa8c39c34ca4c6e155091b579c0',
    ] as $path => $hash) {
        ensure($entries[$path] === $hash, "Unexpected packaged source: $path");
    }
    $ui = $zip->getFromName('studio/public/build/app.js');
    ensure(str_contains($ui, 'desktop-format') && str_contains($ui, 'Download signature'), 'Missing Studio package controls');
    rcStudioTemplate($zip->getFromName('studio/templates/surface-build.yml'), $pins->sdk);
    foreach (['start.php', 'mcp.php', 'public/index.php', 'public/build/app.js', 'public/build/app.css', 'vendor/autoload.php'] as $name) {
        ensure($zip->statName("studio/$name")['size'] > 0, "Missing Studio file: $name");
    }
    $manifest = readJson(ROOT . '/templates/composer.json');
    $manifest->provide = (object) ['surfacephp/surface' => $pins->sdk];
    ensure(!isset($manifest->repositories) && json_decode($zip->getFromName('templates/composer.json'), flags: JSON_THROW_ON_ERROR) == $manifest,
        'Different project template');
    $sources = rcSourceMap($target);
    foreach ($sources as $name => $path) {
        ensure(in_array($entries[$name], rcSourceHashes(ROOT . "/$path", $target === 'windows-x64'), true), "Stale SDK file: $path");
    }
    foreach (array_diff_key($entries, $sources) as $name => $_) {
        ensure(!str_contains("/$name", '/sdk/src/') || !str_ends_with($name, '.php'), 'Different SDK PHP source set');
    }
    if ($target === 'linux-x64') {
        rcMobileResources($entries, 'android/assets/');
        ensure(isset($entries['web-cli-only'], $entries['android/host-api.jar'], $entries['android/res/xml/surface_network_security.xml'])
            && $zip->statName('android/runtime.zip')['comp_method'] === ZipArchive::CM_STORE, 'Incomplete Linux or Android runtime');
    }
    if ($target === 'macos-arm64') {
        $work = temporary(sys_get_temp_dir(), 'ios-builder-');
        $input = $zip->getStream('ios-builder.tar.gz');
        try {
            rcWriteMember($input, "$work/ios.tar.gz", $zip->statName('ios-builder.tar.gz')['size'], 0600, new RcStream());
            rcBuilder("$work/ios.tar.gz", iosBuilderSources());
        } finally {
            fclose($input);
            removeTree($work);
        }
    }
    $assets = json_decode($zip->getFromName('plugin-assets.json'), true, flags: JSON_THROW_ON_ERROR);
    $zip->close();
    $runners = $target === 'windows-x64' ? ['surface-core.exe', 'surface-app.exe'] : RC_EXECUTABLES[$target];
    $executables = array_intersect_key($entries, array_flip($runners));
    ensure(count($executables) === count($runners), 'Missing runtime digests');
    return [$assets, ['files' => count($entries), 'bytes' => $bytes, 'sources' => count($sources), 'executables' => $executables,
        'contents' => hash('sha256', json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))]];
}

function rcCompanions(string $target, array $assets, array $inventory): array
{
    [$prefix, $ext] = ['linux-x64' => ['linux/lib', 'so'], 'macos-arm64' => ['macos/arm64/lib', 'dylib'],
        'windows-x64' => ['windows/x64/', 'dll']][$target];
    $mobile = $target === 'linux-x64' ? ['android/arm64-v8a/libsurface_plugin_device.so', 'android/x86_64/libsurface_plugin_device.so'] : [];
    ensure(count($assets) === 23 + count($mobile) && !array_diff($mobile, array_keys($assets)), 'Unknown or missing native library');
    $files = [];
    foreach ($assets as $name => $value) {
        $file = str_replace('/', '-', $name);
        ensure((in_array($name, $mobile, true) || preg_match("~^{$prefix}surface_plugin_[a-z0-9_]+\\.$ext$~D", $name))
            && rcHash($value) && ($inventory[$file] ?? null) === $value, "Different library: $name");
        $files[] = $file;
    }
    return $files;
}

function rcRelease(string $folder, string $target, string $trustedCatalog): array
{
    return verifyPlatformBuild($folder, $target, $trustedCatalog, null);
}

function verifyPlatformBuild(string $folder, string $target, string $trustedCatalog, ?string $integration): array
{
    $kit = "$folder/release";
    $pins = readJson(__DIR__ . '/component-versions.json');
    $version = $pins->sdk;
    ensure(isset(RC_TARGETS[$target]) && preg_match('/^1\.0\.0(?:-rc\.[1-9][0-9]?)?$/D', $version), 'Expected a candidate SDK');
    rcValidateCatalog($trustedCatalog, $pins);
    $catalog = rcReleaseFiles($trustedCatalog);
    $inventory = rcReleaseFiles($kit);
    ensure(array_filter($inventory, fn($name) => str_starts_with($name, 'catalog/'), ARRAY_FILTER_USE_KEY) === $catalog,
        'Different source and platform catalogs');
    $archive = "surface-sdk-$target.zip";
    $manifest = "install-$target.txt";
    $sdk = $inventory[$archive];
    $index = ['schema' => 1, 'releases' => [['version' => $version, 'artifacts' => [$target => ['url' => $archive, 'sha256' => $sdk]]]]];
    if ($integration !== null) {
        $index['integration'] = $integration;
    }
    ensure(readJson("$kit/release-index.json") == json_decode(json_encode($index, JSON_THROW_ON_ERROR))
        && file_get_contents("$kit/$manifest") === "$version $sdk\n", 'Wrong SDK manifest or index');
    $installers = $target === 'windows-x64' ? ['install.sh', 'install.ps1'] : ['install.sh'];
    foreach ($installers as $file) {
        ensure(in_array($inventory[$file], rcSourceHashes(ROOT . "/installer/$file", $target === 'windows-x64'), true), "Changed installer: $file");
    }
    $includes = [...array_keys($catalog), ...$installers, $manifest, $archive, 'release-index.json'];
    if ($target === 'linux-x64') {
        ensure($inventory['start-studio.sh'] === hash_file('sha256', __DIR__ . '/local-kit/start-studio.sh'), 'Changed Studio launcher');
        $includes[] = 'start-studio.sh';
    }
    $pin = $catalog['catalog/catalog.json'];
    [$assets, $info] = rcSdkContents("$kit/$archive", $target, $pins, $pin, $integration);
    array_push($includes, ...rcCompanions($target, $assets, $inventory));
    sort($includes, SORT_STRING);
    ensure(array_keys($inventory) === $includes, 'Unexpected release files');
    $system = explode('-', $target)[0];
    $abi = rcDesktopAbi($folder, $system, $assets, $version);
    $smoke = readJson("$folder/$system-result.json");
    ensure(rcExactMap($smoke, ['ok' => true, 'platform' => $system, 'classCount' => 1, 'animation' => true]), 'Wrong native smoke result');
    $result = compact('target', 'version', 'sdk', 'assets', 'abi', 'smoke') + ['catalog' => $pin, 'archive' => $info, 'release' => $inventory];
    $result['exports'] = rcDesktopExports($folder, $target, $sdk, $pin);
    $result['executables'] = $info['executables'];
    if ($system === 'windows') {
        $result['portable'] = rcWindowsRuntime(readJson("$folder/runtime.json"), "$kit/$archive", $assets);
    }
    if ($system === 'linux') {
        $path = "$folder/contracts.jsonl";
        $sha256 = hash_file('sha256', $path);
        $rows = file($path, FILE_IGNORE_NEW_LINES);
        ensure(count($rows) === 146 && $sha256 === 'b621d31bc69c4c50ea4f6f877796ad7612c98db001da4f77f8c2e24338bb4caf',
            'Missing or changed native contract observations');
        foreach ($rows as $i => $line) {
            [$name, $ok, $error] = json_decode($line, flags: JSON_THROW_ON_ERROR);
            ensure($name && $ok === true && $error === null && ($name === 'complete') === ($i === 145), 'Incomplete native contract');
        }
        $result['contracts'] = ['count' => 145, 'sha256' => $sha256];
        $result['projects'] = rcPublicProjects($kit, readJson("$folder/plugins/results.json"));
    }
    return $result;
}

function rcInstalledReport(string $suite, string $commit, string $candidate, string $folder, ?callable $verify = null): array
{
    $verify ??= rcInstalled(...);
    $result = $verify($suite, $commit, $candidate, $folder);
    $file = "$folder/verified.json";
    $json = testReportJson($result);
    ensure(!is_link($file) && file_get_contents($file) === $json, 'Different installed observations');
    return ['verified' => hash('sha256', $json), 'result' => $result];
}

if (realpath($argv[0]) === __FILE__) {
    [$target, $candidate, $catalog] = array_splice($argv, 1, 3);
    $args = options(['report']);
    ensure(isset($args['report']) && !isset($args[0]), 'Expected --report FILE');
    $result = rcRelease($candidate, $target, $catalog);
    testReport($args['report'], $result);
    echo "$target {$result['version']} {$result['sdk']} {$result['archive']['files']} SDK files, ", count($result['assets']), " native libraries\n";
    echo 'Release report SHA-256: ', hash_file('sha256', $args['report']), "\n";
}
