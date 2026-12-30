<?php

declare(strict_types=1);

require_once __DIR__ . '/build.php';

const REVISION = '7b4d3a743925613d6b709ed111032741c7f49383';

const REPOSITORY = 'https://github.com/longbridge/nsh';

// Expand only the inherited fields used by the pinned NSH crates.
function standaloneManifest(string $source): string
{
    $manifest = "$source/Cargo.toml";
    $workspace = file_get_contents(dirname($source, 2) . '/Cargo.toml');
    $text = str_replace("\r\n", "\n", file_get_contents($manifest));
    $text = str_replace("[lints]\nworkspace = true\n", '', $text);
    $git = 'git = "' . REPOSITORY . '", rev = "' . REVISION . '"';
    $text = str_replace('nsh-core = { path = ".",', "nsh-core = { $git,", $text);
    preg_match('/^\[workspace\.package\]\s*(.*?)(?=^\[)/ms', $workspace, $section);
    preg_match_all('/^([\w-]+)\s*=\s*("[^"]*"|true|false)/m', $section[1], $fields, PREG_SET_ORDER);
    foreach ($fields as [, $key, $value]) {
        $text = preg_replace('/^' . preg_quote($key, '/') . '\.workspace = true$/m', "$key = $value", $text);
    }
    preg_match('/^\[workspace\.dependencies\]\s*(.*?)(?=^\[|\z)/ms', $workspace, $section);
    preg_match_all('/^([\w-]+)\s*=\s*("[^"]*"|\{[^}]*\})/m', $section[1], $deps, PREG_SET_ORDER);
    foreach ($deps as [, $name, $value]) {
        $spec = $value[0] === '"' ? "version = $value" : trim(substr($value, 1, -1));
        $spec = preg_replace('/\bpath\s*=\s*"[^"]*"/', $git, $spec);
        $pattern = '/^' . preg_quote($name, '/') . '(?:\.workspace = true|\s*=\s*\{ workspace = true([^}]*)\})$/m';
        $text = preg_replace_callback(
            $pattern,
            static function ($m) use ($name, $spec) {
                $extra = trim($m[1] ?? '', ", \n\r\t");
                $features = '/\bfeatures\s*=\s*\[([^\]]*)\]/';
                if (preg_match($features, $extra, $added) && preg_match($features, $spec, $base)) {
                    preg_match_all('/"[^"]+"/', $base[1] . ',' . $added[1], $items);
                    $spec = str_replace($base[0], 'features = [' . implode(', ', array_unique($items[0])) . ']', $spec);
                    $extra = trim(str_replace($added[0], '', $extra), ", \n\r\t");
                }
                return "$name = { " . $spec . ($extra ? ", $extra" : '') . ' }';
            },
            $text,
        );
    }
    ensure(!preg_match('/workspace\s*=\s*true/', $text), "Unexpected workspace inheritance in $manifest");
    return $text;
}

function overlay(string $name, array $excluded = []): string
{
    $patches = $name === 'nsh-platform-linux'
        ? [
            ROOT . '/platform/linux/nsh-initial-appearance.patch',
            ROOT . '/platform/linux/nsh-software-rendering.patch',
        ]
        : [];
    $hash = substr(
        hash(
            'sha256',
            implode(array_map('file_get_contents', $patches)) . json_encode($excluded) . file_get_contents(__FILE__),
        ),
        0,
        16,
    );
    $base = realpath(ROOT) . '/.surface';
    $dest = "$base/$name-" . substr(REVISION, 0, 7) . "-$hash";
    if (is_file("$dest/.ready")) {
        return $dest;
    }
    preg_match('/^host: (\S+)/m', output(['rustc', '-vV']), $host);
    $platform = $name === 'nsh-platform-ios' ? 'aarch64-apple-ios-sim' : $host[1];
    $catalog = json_decode(output([
        'cargo',
        'metadata',
        '--locked',
        '--format-version',
        '1',
        '--filter-platform',
        $platform,
    ], ROOT), flags: JSON_THROW_ON_ERROR);
    $crate = array_find(
        $catalog->packages,
        fn($p) => $p->name === $name && str_ends_with($p->source ?? '', '#' . REVISION),
    );
    ensure($crate !== null, "Missing pinned $name");
    $source = dirname($crate->manifest_path);
    ensure(trim(output(['git', 'rev-parse', 'HEAD'], $source)) === REVISION, 'Unexpected NSH revision');
    directory($base);
    $temp = temporary($base, "$name-");
    try {
        $stage = "$temp/crate";
        copyTree($source, $stage);
        file_put_contents("$stage/Cargo.toml", standaloneManifest($source));
        foreach ($patches as $patch) {
            output(['patch', '--batch', '--fuzz=0', '-p1', '-i', $patch], $stage);
        }
        if ($name === 'nsh-platform-ios') {
            $file = "$stage/src/app.rs";
            $anchor = 'unsafe { config.setDelegateClass(Some(SceneDelegate::class())) };';
            $code = <<<'RUST'
                unsafe extern "C" {
                                fn surface_register_shortcuts(delegate: *const std::ffi::c_void, options: *const std::ffi::c_void);
                            }
                            // SAFETY: both Objective-C objects are borrowed only during the call.
                            unsafe {
                                surface_register_shortcuts(std::ptr::from_ref(SceneDelegate::class()).cast(),
                                                           std::ptr::from_ref(_options).cast());
                            }
                RUST;
            $text = str_replace($anchor, $code . "\n            " . $anchor, file_get_contents($file), $count);
            ensure($count === 1, 'Unexpected NSH scene delegate setup');
            file_put_contents($file, $text);
        }
        if ($excluded) {
            $file = "$stage/src/runtime/mod.rs";
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            foreach ($excluded as $module) {
                foreach (["mod $module;", "            .module::<{$module}::" . ucfirst($module) . '>()'] as $line) {
                    $keys = array_keys($lines, $line, true);
                    ensure(count($keys) === 1, "Unexpected NSH registry for $module");
                    unset($lines[$keys[0]]);
                }
            }
            file_put_contents($file, implode("\n", $lines) . "\n");
        }
        touch("$stage/.ready");
        try {
            ensure(rename($stage, $dest), "Cannot install $name overlay");
        } catch (RuntimeException $error) {
            // A concurrent build may have installed the identical overlay.
            if (!is_file("$dest/.ready")) {
                throw $error;
            }
        }
    } finally {
        removeTree($temp);
    }
    return $dest;
}

function overlays(string $features, bool $linux, bool $ios = false): array
{
    $paths = $linux ? [overlay('nsh-platform-linux')] : [];
    if ($ios) {
        $paths[] = overlay('nsh-platform-ios');
    }
    $enabled = explode(',', $features);
    if (!in_array('full', $enabled, true)) {
        $excluded = array_diff(['clipboard', 'haptics', 'notifications', 'files'], $enabled);
        if ($excluded) {
            $paths[] = overlay('nsh-core', str_replace('files', 'picker', array_values($excluded)));
        }
    }
    return $paths;
}

if (realpath($argv[0]) === __FILE__) {
    $args = options(['features'], ['linux', 'ios-shortcuts']);
    echo
        json_encode(
            overlays($args['features'] ?? 'full', isset($args['linux']), isset($args['ios-shortcuts'])),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";
}
