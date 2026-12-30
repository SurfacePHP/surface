<?php

declare(strict_types=1);

require_once __DIR__ . '/../rc-archive.php';
require_once ROOT . '/tests/process.php';

const KIT_FORMATS = ['appimage', 'deb', 'flatpak', 'pacman', 'rpm'];
const KIT_SCREENSHOTS = ['initial', 'focused', 'recorded', 'cleared', 'correct', 'incorrect'];
const KIT_OBSERVATION_LIMIT = 16 << 20;

// Use a fixed allowlist rather than uploading the workspace. In particular,
// installers, certificates, temporary profiles and browser logs stay on the VM.
function rehearsalFiles(string $platform): array
{
    $names = match ($platform) {
        'linux-x64' => ['device/results.json', 'Selected packages/results.json', 'studio/observations.json', 'shortcut/events.json', 'links/host.json',
            ...array_map(fn($name) => "shortcut/$name.png", KIT_SCREENSHOTS),
            ...array_map(fn($name) => "formats/$name.json", KIT_FORMATS)],
        'windows-x64' => ['portable/runtime.json', 'browser/desktop.json', 'deployment.json'],
        'macos-arm64' => ['apple/sources.json', 'apple/mac.json', 'apple/simulator.json', 'browser/desktop.json', 'deployment.json'],
    };
    $names[] = 'input.json';
    $names[] = "verified/$platform.json";
    sort($names, SORT_STRING);
    return $names;
}

function collectRehearsal(string $temp, string $platform): string
{
    $out = "$temp/observations";
    ensure(!is_link($out) && !file_exists($out) && mkdir($out, 0700), 'Expected a fresh report folder');
    $budget = new RcStream();
    $remaining = KIT_OBSERVATION_LIMIT;
    $files = [];
    foreach (rehearsalFiles($platform) as $name) {
        $base = str_starts_with($name, 'formats/') ? $temp : "$temp/rehearsal";
        $path = "$base/$name";
        $expected = str_replace('\\', '/', realpath($base)) . "/$name";
        ensure(!is_link($base) && is_file($path) && !is_link($path) && str_replace('\\', '/', realpath($path)) === $expected
            && filesize($path) > 0 && ($remaining -= filesize($path)) >= 0, "Missing or invalid observation: $name");
        directory(dirname("$out/$name"));
        ensure(copy($path, "$out/$name"), "Cannot retain $name");
        $files[$name] = $budget->digest("$out/$name");
    }
    testReport("$out/manifest.json", compact('platform', 'files'));
    return $budget->digest("$out/manifest.json");
}

if (realpath($argv[0]) === __FILE__) {
    umask(0077);
    $platform = match (PHP_OS_FAMILY) {
        'Linux' => 'linux-x64', 'Darwin' => 'macos-arm64', 'Windows' => 'windows-x64',
    };
    ensure(getenv('RUNNER_ENVIRONMENT') === 'github-hosted' && getenv('GITHUB_REPOSITORY') === 'SurfacePHP/surface'
        && !getenv('GH_TOKEN') && !getenv('GITHUB_TOKEN') && getenv('RUNNER_TEMP') && $argc === 2 && $argv[1] === $platform,
        'Use the disposable rehearsal runner');
    $pin = collectRehearsal(getenv('RUNNER_TEMP'), $platform);
    echo "Rehearsal manifest $platform: $pin\n";
}
