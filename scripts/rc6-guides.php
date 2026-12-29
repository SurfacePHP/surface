<?php

declare(strict_types=1);

// The same supplement can run against the original RC.6 checkout without
// replacing the SDK, project fixtures, plugin ZIPs or their version pins.
const RC_GUIDES = ['docs/plugin-platforms.md', 'docs/plugins.md', 'platform/apple/plugins/README.md'];

function rcGuideEntries(): array
{
    $guides = [];
    foreach (RC_GUIDES as $name) {
        $guides[$name] = ROOT . "/$name";
    }
    // This section only applies to a recursive source checkout. Its links
    // point to contributor setup and a historical beta audit outside the kit.
    $text = file_get_contents($guides['docs/plugins.md']);
    $start = strpos($text, "\n## Contributing to the plugin catalog\n");
    $end = strpos($text, "\n## Shared plugin skeleton\n");
    ensure($start !== false && $end !== false && $end > $start, 'Review plugin guide boundaries');
    $guides['docs/plugins.md'] = new RcKitText(substr($text, 0, $start) . substr($text, $end));
    return $guides;
}

function rcGuideLinks(array $entries): int
{
    $documents = [];
    foreach ($entries as $name => $entry) {
        if (str_ends_with($name, '.md')) {
            $documents[$name] = $entry instanceof RcKitText ? $entry->bytes : file_get_contents($entry);
        }
    }
    $count = 0;
    foreach ($documents as $source => $text) {
        preg_match_all('~\]\(([^)\r\n]+)\)~', $text, $matches);
        foreach ($matches[1] as $link) {
            if (str_starts_with($link, 'https://') || str_starts_with($link, 'http://')) {
                continue;
            }
            [$path, $anchor] = array_pad(explode('#', $link, 2), 2, '');
            ensure(!str_starts_with($path, '/'), "Absolute link in $source: $link");
            $parts = [];
            foreach (explode('/', $path === '' ? $source : dirname($source) . "/$path") as $part) {
                if ($part === '..') {
                    ensure(array_pop($parts) !== null, "Link outside kit: $source $link");
                } elseif ($part !== '.' && $part !== '') {
                    $parts[] = $part;
                }
            }
            $name = implode('/', $parts) . (str_ends_with($path, '/') ? '/README.md' : '');
            ensure(isset($entries[$name]), "Missing kit link: $source $link");
            if ($anchor !== '') {
                preg_match_all('/^#{1,6} +(.+)$/m', $documents[$name], $headings);
                $ids = array_map(static fn($heading) => str_replace(' ', '-',
                    preg_replace('/[^a-z0-9 _-]/', '', strtolower(trim($heading)))), $headings[1]);
                ensure(in_array($anchor, $ids, true), "Missing kit heading: $source $link");
            }
            ++$count;
        }
    }
    return $count;
}

function rcShortcutProject(array $entries): array
{
    $path = 'examples/nsh-shortcut/app.php';
    ensure(!isset($entries[$path]), 'Shortcut project already exists');
    $updates = [$path => $entries['examples/nsh-shortcut.php']];
    foreach (['START-HERE.md', 'docs/release-1.0.0.md', 'docs/wiki/Native-API.md'] as $name) {
        $text = file_get_contents($entries[$name]);
        $text = str_replace(['run examples/nsh-shortcut.php', 'run .\examples\nsh-shortcut.php'],
            ['run examples/nsh-shortcut', 'run .\examples\nsh-shortcut'], $text, $count);
        ensure($count === 1, "Review shortcut command: $name");
        $updates[$name] = new RcKitText(str_replace('(examples/nsh-shortcut.php)', "($path)", $text));
    }
    return $updates;
}

function rcCompleteGuides(array &$entries, array &$result, string $snapshot, object $source): void
{
    $inputs = rcVerifyCheckout($snapshot, $source->sha, RC_GUIDES);
    $guides = rcGuideEntries();
    ensure(!array_intersect_key($entries, $guides), 'Kit guide would overwrite an existing file');
    $guides += rcShortcutProject($entries);
    $entries = $guides + $entries;
    $result['inputs'] += $inputs;
    $result['files'] = rcKitHashes($guides, new RcStream()) + $result['files'];
    ensure($result['files']['examples/nsh-shortcut/app.php'] === $result['inputs']['examples/nsh-shortcut.php'],
        'Changed shortcut project');
    ksort($result['inputs'], SORT_STRING);
    ksort($result['files'], SORT_STRING);
    $result['guideLinks'] = rcGuideLinks($entries);
    $result['guideBuilder'] = hash_file('sha256', __FILE__);
    ensure($result['guideLinks'] >= 50, 'Missing local package links');
    echo "Verified $result[guideLinks] local Markdown links\n";
}
