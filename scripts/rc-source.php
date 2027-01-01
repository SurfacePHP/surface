<?php

declare(strict_types=1);

require_once __DIR__ . '/build.php';
require_once __DIR__ . '/source-policy.php';

function validateCandidate(string $branch, object $pins, array $plugins): string
{
    if ($pins->sdk === '1.0.0') {
        ensure($branch === 'release/1.0.0', 'Expected exact RC branch or stable release branch');
        foreach (['studio', 'go', 'dev-client', 'plugin-skeleton'] as $component) {
            ensure($pins->$component === $pins->sdk, "Non-stable component: $component");
        }
        ensure(array_unique(array_values((array) $pins->plugins)) === ['1.0.0'], 'Non-stable plugin');
    } else {
        ensure(preg_match('/^1\.0\.0-rc\.[1-9][0-9]?$/D', $pins->sdk) && $branch === "ci/rc/$pins->sdk", 'Expected exact RC branch');
    }
    return validatePluginSelection($pins, $plugins);
}

function validatePluginSelection(object $pins, array $plugins): string
{
    $public = (array) $pins->plugins;
    ensure(count($plugins) === 84 && count($public) === 84 && !array_diff_assoc(inTreePlugins(), $public)
        && !array_diff(array_keys($public), $plugins), 'Unexpected plugin list');
    return $pins->sdk;
}

// Integration uses the current compatibility pins. Its builds have a commit
// identity only and must never pass validateCandidate() for release delivery.
function validateIntegration(string $branch, string $sha, object $pins, array $plugins): string
{
    ensure($branch === 'ci/v1-integration' && preg_match('/^[0-9a-f]{40}$/D', $sha)
        && $pins->sdk === '1.0.0-rc.6' && $pins->studio === $pins->sdk, 'Wrong integration source or base');
    validatePluginSelection($pins, $plugins);
    return "integration-$sha";
}

if (realpath($argv[0]) !== __FILE__) {
    return;
}

$pins = readJson(__DIR__ . '/component-versions.json');
$plugins = array_diff(scandir(ROOT . '/plugins'), ['.', '..']);
$embedded = array_map(fn($file) => basename(dirname($file)), glob(ROOT . '/packages/*/composer.json'));
ensure(count($embedded) === 50 && !array_diff($embedded, array_keys(inTreePlugins())), 'Unexpected in-tree package');
$plugins = array_merge($plugins, $embedded);
$branch = $argv[1];
if ($branch === 'ci/v1-integration') {
    $head = trim(output(['git', 'rev-parse', 'HEAD'], ROOT));
    ensure(trim(output(['git', 'branch', '--show-current'], ROOT)) === $branch
        && (!getenv('GITHUB_ACTIONS') || (getenv('GITHUB_SHA') === $head && getenv('GITHUB_REF_NAME') === $branch)),
        'Wrong integration checkout');
    $identity = validateIntegration($branch, $head, $pins, $plugins);
} else {
    $identity = validateCandidate($branch, $pins, $plugins);
}
run(['git', 'diff', '--quiet', '--no-ext-diff', '--'], ROOT);
$files = output(['git', 'ls-files', '-s', '-z'], ROOT);
$untracked = output(['git', 'ls-files', '--others', '--exclude-standard', '-z'], ROOT);
ensure($files !== '' && $untracked === '', 'Expected a complete, staged candidate');
foreach (explode("\0", rtrim($files, "\0")) as $row) {
    [$attrs, $path] = explode("\t", $row, 2);
    ensure(preg_match('/^100(?:644|755) [a-f0-9]+ 0$/D', $attrs) && is_file(ROOT . "/$path")
        && !is_link(ROOT . "/$path") && !array_intersect(['.surface', '.env', 'target', 'vendor', 'node_modules', 'SURFACE-V1-PROMPT.md'],
            explode('/', $path)), "Unresolved repository or unexpected input: $path");
    checkSourceName($path);
    if (preg_match('/\.(zip|aar|jar|apk|aab|ipa|msix)$/iD', $path)) {
        checkSourceZip(ROOT . "/$path");
    } elseif ($path !== 'AGENTS.md') {
        checkSourceText($path, file_get_contents(ROOT . "/$path"));
    }
}
foreach (['AGENTS.md', 'apps/surface-go/composer.lock', 'tools/local-dev-client/LICENSE', 'tools/plugin-skeleton/LICENSE'] as $path) {
    ensure(is_file(ROOT . "/$path"), "Missing component: $path");
}
echo "Source verified: $identity, 84 plugins\n";
