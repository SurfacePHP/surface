<?php

declare(strict_types=1);

require_once __DIR__ . '/cli.php';

function checkSourceName(string $path): void
{
    $path = str_replace('\\', '/', $path);
    ensure(preg_match('~(?:^|/)(?:__pycache__|\.venv|venv|\.pytest_cache)(?:/|$)|\.(?:py[coiwzd]?|pywz|ipynb|whl|egg|pyx|pxd)$|(?:^|/)(?:pyproject\.toml|Pipfile(?:\.lock)?|requirements[^/]*\.txt|poetry\.lock|uv\.lock|\.python-version)$~iD', $path) === 0,
        "Disallowed build input: $path");
}

function checkSourceText(string $path, string $bytes): void
{
    if (str_contains(substr($bytes, 0, 8192), "\0")) {
        return;
    }
    // A configure switch disabling a binding is intentional.
    $text = str_replace('--without-python', '', $bytes);
    // Preserve commands even on lines containing known upstream documentation.
    if (str_ends_with($path, '/monolog/monolog/README.md')) {
        $text = preg_replace('~^This library is heavily inspired by P[y]thon\'s \[Logbook\]\(https://logbook\.readthedocs\.io/en/stable/\)~m', '', $text);
    }
    if (str_ends_with($path, '/symfony/string/AbstractUnicodeString.php')) {
        $text = preg_replace('~^([ \t]*\* Based on https://github\.com/jquast/wcwidth, a )P[y]thon implementation of ~m', '$1', $text);
    }
    if (str_ends_with($path, '/symfony/finder/Finder.php')) {
        $text = preg_replace('~^[ \t]*\*[ \t]+\$finder->name\(\[\'test\.p[y]\', \'test\.php\'\]\)~m', '', $text);
    }
    // Distinguish package commands from the picture-in-picture state used by the native runtime.
    $binary = '(?:p[y]thon|p[y]py)(?:\d+(?:\.\d+)*)?(?:\.exe)?';
    $manager = 'p[i]p(?:\d+(?:\.\d+)*)?(?:\.exe)?';
    $subcommand = '(?:install|download|uninstall|freeze|inspect|list|show|check|config|search|cache|index|wheel|hash|completion|debug|help|lock)\b';
    ensure(preg_match('~^#![^\r\n]*\b' . $binary . '|(?:^|[\s/\'"=;|`(])' . $binary . '(?=[\s\'";|`,)]|$)'
        . '|(?:^|[\s/\'"=;|`(])' . $manager . '(?:(?:[\'"]?\s+|[\'"]\s*,\s*[\'"])(?:-|' . $subcommand . ')|$)'
        . '|\b[\w-]+\.py(?:[\'"\s`,)]|$)|actions/setup-p[y]thon@~im', $text) === 0,
        "Disallowed interpreter or script reference: $path");
}

function checkSourceZip(string $path, int $depth = 0, ?callable $pace = null): void
{
    ensure($depth <= 8, 'Excessive archive nesting');
    $zip = new ZipArchive();
    ensure($zip->open($path, ZipArchive::RDONLY) === true, "Unreadable ZIP: $path");
    try {
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entry = $zip->statIndex($i);
            $name = str_replace('\\', '/', $entry['name']);
            checkSourceName($name);
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (preg_match('/\.(zip|aar|jar|apk|aab|ipa|msix)$/iD', $name)) {
                $temp = tmpfile();
                $input = $zip->getStreamIndex($i);
                try {
                    for ($left = $entry['size']; $left > 0; $left -= $count) {
                        $count = stream_copy_to_stream($input, $temp, min(65536, $left));
                        ensure($count > 0, "Truncated archive: $name");
                        if ($pace) {
                            $pace($count);
                        }
                    }
                    fflush($temp);
                    checkSourceZip(stream_get_meta_data($temp)['uri'], $depth + 1, $pace);
                } finally {
                    fclose($input);
                    fclose($temp);
                }
            } else {
                $input = $zip->getStreamIndex($i);
                try {
                    $prefix = fread($input, 8192);
                    if ($pace) {
                        $pace(strlen($prefix));
                    }
                    if (str_contains($prefix, "\0")) {
                        continue;
                    }
                    $length = strlen($prefix);
                    $tail = $prefix;
                    while (!feof($input)) {
                        $chunk = fread($input, 65536);
                        ensure($chunk !== false && ($chunk !== '' || feof($input)), "Unreadable ZIP entry: $name");
                        $length += strlen($chunk);
                        if ($pace) {
                            $pace(strlen($chunk));
                        }
                        $tail .= $chunk;
                        $end = strrpos($tail, "\n");
                        if ($end !== false) {
                            checkSourceText($name, substr($tail, 0, $end + 1));
                            $tail = substr($tail, $end + 1);
                        }
                        ensure(strlen($tail) <= 16 * 1024 * 1024, "Oversized text line: $name");
                    }
                    checkSourceText($name, $tail);
                    ensure($length === $entry['size'], "Truncated text entry: $name");
                } finally {
                    fclose($input);
                }
            }
        }
    } finally {
        $zip->close();
    }
}

if (realpath($argv[0]) === __FILE__) {
    ensure($argc > 1, 'Supply one or more archives');
    foreach (array_slice($argv, 1) as $file) {
        checkSourceZip($file);
        echo "Verified ZIP inputs: $file\n";
    }
}
