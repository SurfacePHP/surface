<?php

declare(strict_types=1);

require __DIR__ . '/support.php';
require ROOT . '/scripts/plugins.php';
require ROOT . '/autoload.php';
$go = $argv[2] ?? ROOT . '/apps/surface-go';
require "$go/vendor/autoload.php";

use Surface\Charts\Charts;
use Surface\Editor\Editor;
use Surface\EmojiPicker\EmojiPicker;
use Surface\Math\Math;
use Surface\Photos\Photos;
use Surface\Push\Push;
use Surface\RichEditor\RichEditor;
use Surface\Speech\Speech;
use Surface\SyntaxHighlight\SyntaxHighlight;
use Surface\Terminal\Terminal;

function treeHashes(string $path): array
{
    $result = [];
    if (is_dir($path)) {
        foreach (filesIn($path) as $name => $file) {
            $result[$name] = hash_file('sha256', $file);
        }
    }
    return $result;
}

if (isset($argv[2])) {
    foreach (['app.php', 'Servers.php', 'composer.json', 'composer.lock', 'vendor/autoload.php'] as $file) {
        ensure(is_file("$go/$file"), "Missing Go build input: $file");
        if ($file !== 'vendor/autoload.php') {
            ensure(hash_file('sha256', "$go/$file") === hash_file('sha256', ROOT . "/apps/surface-go/$file"), $file);
        }
    }
    foreach (['android', 'ios'] as $folder) {
        ensure(
            treeHashes("$go/branding/$folder") == treeHashes(ROOT . "/apps/surface-go/branding/$folder"),
            "Incomplete $folder branding",
        );
    }
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($go, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    ) as $item) {
        ensure(
            !$item->isLink() && !in_array($item->getFilename(), ['.git', 'target', '.surface', '.env'], true),
            "Unexpected Go input: $item",
        );
    }
}
$required = array_filter(array_keys((array) readJson("$go/composer.json")->require), fn($name) => str_starts_with(
    $name,
    'surfacephp/',
));
$allowed = new ReflectionClass(Surface\PreviewPlugins::class)->getConstant('PLUGINS');
$routes = [];
$project = workspace();
directory("$project/vendor/composer");
$metadata = "$project/vendor/composer/installed.json";
$plugins = discover($go);
ensure(
    count($plugins) === 23
    && !array_diff([
        'background_tasks',
        'ble',
        'calendar',
        'contacts',
        'force_update',
        'native_maps',
        'nfc',
        'screenshots',
        'shortcuts',
        'text_to_speech',
    ], array_keys($plugins)),
    'Incomplete plugin registry',
);
ensure(
    nativeFeatures($go) === [
        'charts',
        'editor',
        'emoji-picker',
        'files',
        'highlight',
        'math',
        'photos',
        'push',
        'rich-editor',
        'speech',
        'terminal',
    ],
    'Unexpected features',
);
$apple = trim(output([PHP_BINARY, ROOT . '/platform/apple/plugins/select.php', $go]));
$ids = array_map(fn($line) => explode('=', $line, 2)[0], explode("\n", $apple));
sort($ids);
ensure($ids === array_keys($plugins), 'Apple selection mismatch');
$manifests = glob(ROOT . '/plugins/*/composer.json');
ensure(count($manifests) === 34 && count($required) === 33, 'Expected 34 plugins, 33 in Surface Go');
foreach ($manifests as $file) {
    $source = dirname($file);
    $slug = basename($source);
    $package = readJson($file);
    $name = "surfacephp/$slug";
    ensure(
        $package->name === $name
        && in_array($name, $required, true) === ($slug !== 'admob')
        && $package->license === 'MIT'
        && is_file("$source/LICENSE")
        && is_file("$source/README.md"),
        $slug,
    );
    if ($slug === 'admob') {
        copyTree("$source/android", "$project/vendor/$name/android");
        writeJson($metadata, ['packages' => [$package]]);
        ensure(array_keys(discover($project)) === ['admob'] && !nativeFeatures($project), $slug);
        continue;
    }
    foreach (['src', 'android', 'native/apple-mobile'] as $folder) {
        ensure(treeHashes("$source/$folder") == treeHashes("$go/vendor/$name/$folder"), "Stale Go copy: $slug/$folder");
    }
    foreach (filesIn("$source/src") as $path) {
        preg_match_all(
            "/Native::(?:call|request)\\(\\s*'([^']+)',\\s*'([^']+)'/",
            file_get_contents($path),
            $matches,
            PREG_SET_ORDER,
        );
        foreach ($matches as [, $plugin, $operation]) {
            ensure($plugin === $package->extra->surfacephp->plugin, $path);
            $routes[$plugin][$operation] = true;
        }
    }
    if (is_dir("$source/android")) {
        copyTree("$source/android", "$project/vendor/$name/android");
    }
    writeJson($metadata, ['packages' => [$package]]);
    $id = str_replace('-', '_', $slug);
    if (array_key_exists($id, $plugins)) {
        ensure(array_keys(discover($project)) === [$id] && !nativeFeatures($project), $slug);
    } else {
        $expected = match ($slug) {
            'photos' => ['files', 'photos'],
            'syntax-highlight' => ['highlight'],
            default => [$slug],
        };
        ensure(!discover($project) && nativeFeatures($project) === $expected, $slug);
    }
}
ensure($routes == array_map(fn($ops) => array_fill_keys($ops, true), $allowed), 'Preview operations differ');
writeJson($metadata, ['packages' => []]);
ensure(!discover($project) && !nativeFeatures($project), 'Non-empty Core');
$api = json_decode(
    output([$argv[1] ?? ROOT . '/dist/surface-sdk-dev/surface', '--nsh-api']),
    true,
    flags: JSON_THROW_ON_ERROR,
);
$components = array_column($api['components'], null, 'name');
$callback = static function (): void {};
$rows = [['x' => 1, 'y' => 3]];
$nodes = [
    Editor::view('code', 'hello', 'php', $callback),
    Editor::diff('diff', 'a', 'b'),
    RichEditor::view('doc', onChange: $callback),
    EmojiPicker::view('emoji', $callback),
    Terminal::view('term', $callback),
    Photos::picker('photos', $callback),
    Charts::line('line', $rows, 'x', 'y'),
    Charts::bar('bar', $rows, 'x', 'y'),
    Math::formula('formula', 'x^2'),
    SyntaxHighlight::code('syntax', "```\nhello", 'php'),
];
$props = [];
foreach ($nodes as $node) {
    foreach ([$node, ...$node->children()] as $child) {
        $props[$child->id] = $child->props() + ['class' => $child->class];
    }
}
Push::available($callback);
Push::setPresentation(true, false, false, true, 'thread');
Speech::recognize($callback, 'en-US', false);
Photos::load('photo', $callback, 320, 0.8, true);
Editor::setValue('code', 'changed');
RichEditor::document('doc', $callback);
Terminal::write('term', 'hello');
Photos::pick($callback, limit: 2, maxDimension: 640, quality: 0.75);
// Validate the JSON wire representation consumed by the native runtime.
[$props, $calls] = json_decode(
    json_encode([$props, Surface\NshCallbacks::calls()], JSON_THROW_ON_ERROR),
    true,
    flags: JSON_THROW_ON_ERROR,
);
foreach ($props as $node) {
    $spec = $components[$node['component']];
    ensure(
        !array_diff(array_keys((array) $node['attributes']), array_column($spec['props'], 'name'))
        && !array_diff($node['events'], $spec['events']),
        $node['component'],
    );
}
ensure(
    str_starts_with($props['syntax']['attributes']['markdown'], "````php\n")
    && str_contains($props['bar']['class'], 'fill-blue-500')
    && str_contains($props['line']['class'], 'stroke-blue-500'),
    'Unexpected props',
);
foreach ($calls as $call) {
    ensure(in_array($call['method'], $api['services'], true), $call['method']);
    if ($call['method'] === 'Component.call') {
        [$id, $method] = $call['arguments'];
        $node = $props[$id];
        ensure(
            $node['componentRef']
            && in_array($method, array_column($components[$node['component']]['methods'], 'name'), true),
            $method,
        );
    }
}
ensure(
    $calls[2]['arguments'] == [['lang' => 'en-US', 'interim' => false]]
    && $calls[3]['method'] === 'Photos.loadPicked'
    && end($calls)['method'] === 'Picker.pickImages'
    && end($calls)['arguments'] == [['limit' => 2, 'maxDimension' => 640, 'quality' => .75]],
    'Invalid dispatch',
);
echo "34 plugins: AdMob selection and Surface Go selection, bindings and dispatch passed\n";
