<?php

declare(strict_types=1);

require_once __DIR__ . '/acceptance-process.php';

const CROSS_TARGETS = [
    'windows' => ['x86_64-pc-windows-gnullvm', 'build'],
    'macos' => ['aarch64-apple-darwin', 'check'],
    'macos-x64' => ['x86_64-apple-darwin', 'check'],
    'linux' => ['x86_64-unknown-linux-gnu', 'test'],
];

function crossSourceHash(string $package, string $system): string
{
    $files = [];
    $collect = static function (string $folder, bool $recursive) use (&$collect, &$files, $package): void {
        if (!is_dir($folder)) {
            return;
        }
        foreach (new FilesystemIterator($folder) as $file) {
            if (in_array($file->getFilename(), ['target', '.git'], true)) {
                continue;
            }
            if ($recursive && $file->isDir() && !$file->isLink()) {
                $collect($file->getPathname(), true);
            } elseif (
                $file->isFile() && in_array($file->getExtension(), ['toml', 'lock', 'rs', 'm', 'c', 'h', 'sh'], true)
            ) {
                $files[substr($file->getPathname(), strlen($package) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
    };
    $collect($package, false);
    $collect("$package/native", false);
    $collect("$package/native/desktop", true);
    $collect("$package/native/$system", true);
    ksort($files, SORT_STRING);
    // Preserve the exact spacing of previous source receipts.
    $pairs = [];
    foreach ($files as $name => $digest) {
        $pairs[] = json_encode($name, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . ': "' . $digest . '"';
    }
    return hash('sha256', '{' . implode(', ', $pairs) . '}');
}

function crossExports(string $symbols): array
{
    preg_match_all('/Name: (surface_plugin_\w+)/', $symbols, $matches);
    $exports = array_unique($matches[1]);
    sort($exports);
    ensure(
        str_contains($symbols, 'COFF-x86-64')
        && !array_diff([
            'surface_plugin_id',
            'surface_plugin_abi_version',
            'surface_plugin_call',
            'surface_plugin_free',
        ], $exports),
        'Wrong PE architecture or missing exports',
    );
    return $exports;
}

function crossPlugin(string $package, string $platform, string $targetDir, string $out, array $env): array
{
    [$target, $action] = CROSS_TARGETS[$platform];
    $system = explode('-', $platform)[0];
    $plugin = readJson("$package/composer.json")->extra->surfacephp->plugin ?? null;
    $src = "$package/native/$system";
    $manifest = is_file("$src/Cargo.toml") ? "$src/Cargo.toml" : "$package/Cargo.toml";
    if (!$plugin || !is_dir($src) && !is_file($manifest)) {
        return ['status' => 'N/A', 'reason' => 'No separate desktop library for this platform'];
    }
    $item = ['sourceSha256' => crossSourceHash($package, $system), 'target' => $target];
    if (!is_file($manifest)) {
        ensure($system === 'macos' && is_file("$src/build.sh"), "Missing build script: $package");
        return $item + ['status' => 'BLOCKED', 'reason' => 'Requires macOS SDK and Xcode to build Objective-C bridge'];
    }
    $command = [
        'cargo',
        $action,
        '--locked',
        '--offline',
        '--manifest-path',
        $manifest,
        '--target-dir',
        $targetDir,
        '--target',
        $target,
        ...match ($action) {
            'build' => ['--release'],
            'test' => ['--', '--test-threads=1'],
            default => [],
        },
    ];
    $log = $platform . '-' . basename($package) . '.log';
    $record = ['argv' => $command, 'cwd' => realpath(ROOT), 'log' => $log];
    $start = hrtime(true);
    try {
        captureAcceptance($record, $out, $env, 1200);
    } catch (AcceptanceInterrupted $error) {
        throw $error;
    } catch (RuntimeException $error) {
        $item['reason'] = $error->getMessage();
    }
    $item += compact('command', 'log')
    + [
        'seconds' => round((hrtime(true) - $start) / 1e9, 3),
        'exit' => $record['exit'] ?? null,
        'logSha256' => $record['stdoutSha256'] ?? null,
    ];
    if ($item['exit'] !== 0 || isset($item['reason'])) {
        return $item + ['status' => 'FAIL'];
    }
    if ($system === 'windows') {
        ensure(preg_match('/^[a-z][a-z0-9_]*$/D', $plugin) === 1, 'Invalid plugin ID');
        $library = "surface_plugin_$plugin.dll";
        $path = "$targetDir/$target/release/$library";
        $item['exports'] = crossExports(output(['llvm-readobj', '--coff-exports', $path], ROOT, $env));
        directory("$out/windows/x64");
        $dest = "$out/windows/x64/$library";
        ensure(!file_exists($dest) && copy($path, $dest), "Duplicate or unwritable DLL: $library");
        $item['library'] = $library;
        $item['librarySha256'] = hash_file('sha256', $dest);
    }
    return $item
    + ['status' => 'PASS', 'level' => ['test' => 'unit', 'check' => 'type check', 'build' => 'build'][$action]];
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}
umask(0077);
interruptAcceptance();
$filters = ['package' => [], 'platform' => []];
for ($i = 1; $i < count($argv);) {
    if (preg_match('/^--(package|platform)(?:=(.+))?$/D', $argv[$i], $match)) {
        $filters[$match[1]][] = $match[2] ?? $argv[$i + 1];
        array_splice($argv, $i, isset($match[2]) ? 1 : 2);
    } else {
        ++$i;
    }
}
$args = options(['target-dir', 'source']);
$source = realpath($args['source'] ?? ROOT . '/plugins');
ensure(
    $source
    && isset($args[0], $args['target-dir'])
    && $filters['platform']
    && !array_diff($filters['platform'], array_keys(CROSS_TARGETS)),
    'Expected output, --target-dir and --platform',
);
$packages = array_map(fn($file) => basename(dirname($file)), glob("$source/*/composer.json"));
ensure($packages && !array_diff($filters['package'], $packages), 'Unknown package or missing manifests');
if ($filters['package']) {
    $packages = array_intersect($packages, $filters['package']);
}
ensure(mkdir($args[0], 0700, true), 'Choose a new output directory');
$out = realpath($args[0]);
directory($args['target-dir']);
$targetDir = realpath($args['target-dir']);
$report = ['host' => php_uname(), 'rustc' => output(['rustc', '-Vv']), 'results' => []];
$env = ['CARGO_NET_OFFLINE' => 'true', 'CARGO_BUILD_JOBS' => '1'];
if (in_array('windows', $filters['platform'], true)) {
    $cc = 'x86_64-w64-mingw32-clang';
    $report['cc'] = output([$cc, '--version']);
    $env += [
        'CARGO_TARGET_X86_64_PC_WINDOWS_GNULLVM_LINKER' => $cc,
        'CC_x86_64_pc_windows_gnullvm' => $cc,
        'AR_x86_64_pc_windows_gnullvm' => 'x86_64-w64-mingw32-ar',
    ];
}
foreach (array_unique($filters['platform']) as $platform) {
    foreach ($packages as $name) {
        $case = "$platform/$name";
        try {
            $item = crossPlugin("$source/$name", $platform, $targetDir, $out, $env + getenv());
        } catch (AcceptanceInterrupted $error) {
            throw $error;
        } catch (Throwable $error) {
            $item = ['status' => 'FAIL', 'reason' => $error->getMessage()];
        }
        $report['results'][$case] = $item;
        writeJson("$out/results.json", $report);
        echo "$case {$item['status']}\n";
    }
}
exit((int) in_array('FAIL', array_column($report['results'], 'status'), true));
