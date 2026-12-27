<?php

declare(strict_types=1);

require_once __DIR__ . '/cli.php';

function mavenUrls(string $path): array
{
    return [
        "https://repo.maven.apache.org/maven2/$path",
        "https://maven-central.storage-download.googleapis.com/maven2/$path",
        "https://repo1.maven.org/maven2/$path",
    ];
}

function androidDependencies(bool $json): array
{
    if ($json) {
        return ['android-json.jar' => ['dfb7bae2f404cfe0b72b4d23944698cb716b7665171812a0a4d0f5926c0fac79',
            mavenUrls('com/vaadin/external/google/android-json/0.0.20131108.vaadin1/android-json-0.0.20131108.vaadin1.jar')]];
    }
    return [
        'core.jar' => ['8d8064c1636fdaef7189dd9055c7d59950a8940a12f2293956446ec3c109fd82',
            mavenUrls('com/google/zxing/core/3.5.3/core-3.5.3.jar')],
        'ZXing-LICENSE' => ['3f62881f0566227a24b12e5a754cc79f39aaa94883038e95c94812e1f50af42f', [
            'https://raw.githubusercontent.com/zxing/zxing/zxing-3.5.3/LICENSE',
            'https://api.github.com/repos/zxing/zxing/contents/LICENSE?ref=zxing-3.5.3',
        ]],
    ];
}
function prepareDependencies(string $dest, string $label, array $files, callable $transfer): void
{
    ensure(!is_link($dest) && !file_exists($dest), 'Choose a fresh dependency directory');
    $stage = temporary(dirname($dest), '.dependencies-');
    try {
        foreach ($files as $name => [$pin, $urls]) {
            $file = "$stage/$name";
            foreach ($urls as $url) {
                $host = parse_url($url, PHP_URL_HOST);
                echo "Fetching $label $name from $host\n";
                $headers = $host === 'api.github.com' ? ['-H', 'Accept: application/vnd.github.raw+json'] : [];
                try {
                    $transfer(['curl', '-q', '--proto', '=https', '--proto-redir', '=https', '--max-redirs', '3', '-fsSL',
                        '--max-filesize', '1048576', '--connect-timeout', '10', '--max-time', '30', ...$headers, '--output', $file, $url]);
                } catch (RuntimeException $error) {
                    if (file_exists($file) || is_link($file)) {
                        unlink($file);
                    }
                    continue;
                }
                ensure(!is_link($file) && is_file($file) && hash_file('sha256', $file) === $pin, "$label SHA-256 mismatch: $name");
                echo "$label verified: $name\n";
                continue 2;
            }
            throw new RuntimeException("No source available for $label $name", previous: $error ?? null);
        }
        ensure(!file_exists($dest) && !is_link($dest), 'Dependency directory occupied');
        rename($stage, $dest);
    } finally {
        if (is_dir($stage)) {
            removeTree($stage);
        }
    }
}

if (realpath($argv[0]) === __FILE__) {
    $args = options([], ['android-json']);
    $json = isset($args['android-json']);
    prepareDependencies($args[0], $json ? 'Android JSON' : 'ZXing', androidDependencies($json), run(...));
}
