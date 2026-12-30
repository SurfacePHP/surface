<?php

declare(strict_types=1);

use Surface\Nsh;
use Surface\NshCallbacks;
use Surface\NshClass;
use Surface\Text;

require __DIR__ . '/support.php';
require_once ROOT . '/scripts/prepare-nsh.php';
require_once ROOT . '/autoload.php';

// Inspect the exact dependency selected by Cargo, even with a patched checkout.
$manifest = ROOT . '/nsh-backend/Cargo.toml';
ensure(preg_match('/^host: (.+)$/m', output(['rustc', '-vV']), $host) === 1, message: 'Missing Rust host');
$metadata = json_decode(output([
    'cargo',
    'metadata',
    '--locked',
    '--manifest-path',
    $manifest,
    '--format-version',
    '1',
    '--filter-platform',
    trim($host[1]),
]), flags: JSON_THROW_ON_ERROR);
$core = array_column($metadata->packages, null, 'name')['nsh-core'];
// The SDK and its Android host are built separately from this test crate.
// Catch stale pins before a Java / JNI mismatch reaches the device.
$sourceId = 'git+' . REPOSITORY . '?rev=' . REVISION . '#' . REVISION;
ensure($core->version === '0.12.0' && $core->source === $sourceId, 'Unexpected NSH source');
foreach (['Cargo.lock', 'nsh-backend/Cargo.lock'] as $lock) {
    preg_match_all(
        '~^source = "(git\+https://github\.com/longbridge/nsh[^"]*)"~m',
        file_get_contents(ROOT . "/$lock"),
        $pins,
    );
    ensure(array_unique($pins[1]) === [$core->source], "Mixed NSH revisions in $lock");
}
foreach ([
    'scripts/build-android-sdk.sh',
    'platform/android/build-apk.sh',
    'platform/android/build-library-tool.sh',
] as $script) {
    ensure(str_contains(file_get_contents(ROOT . "/$script"), REVISION), "NSH revision mismatch: $script");
}
$source = file_get_contents(dirname($core->manifest_path) . '/src/element/element_ref.rs');
preg_match_all('/^impl ElementRef \{(.*?)^\}/ms', $source, $blocks);
preg_match_all('/^    pub fn (\w+)\b/m', implode("\n", $blocks[1]), $methods);
$refs = [];
foreach ($methods[1] as $method) {
    if ($method === 'node') {
        continue;
    }
    $refs[] = 'Element.' . lcfirst(str_replace('_', replace: '', subject: ucwords($method, separators: '_')));
}
ensure(in_array('Element.measure', $refs, strict: true), message: 'Failed to read upstream ElementRef');
$work = workspace('nsh');
$report = $metadata->target_directory . '/nsh-api.json';
file_put_contents("$work/refs", implode("\n", $refs));
putenv("SURFACE_NSH_REFS=$work/refs");
putenv("SURFACE_NSH_REPORT=$work/api.json");
echo "NSH {$core->version} / {$host[1]}\n";
if (getenv('CARGO_BUILD_JOBS') === false) {
    putenv('CARGO_BUILD_JOBS=1');
}
run([
    'cargo',
    'test',
    '--quiet',
    '--locked',
    '--manifest-path',
    $manifest,
    '--all-features',
    '--lib',
    '--test',
    'audio',
    '--test',
    'parity',
    '--test',
    'nsh_bridge',
    '--test',
    'slots',
    '--test',
    'slider_drag',
    '--',
    '--test-threads=1',
]);
$api = json_decode(file_get_contents("$work/api.json"), flags: JSON_THROW_ON_ERROR);
ensure(!$api->missing, message: 'Missing NSH APIs');
echo "Registered / upstream:\n";
foreach ($api->counts as $name => [$present, $total]) {
    printf("  %-20s %d/%d\n", $name, $present, $total);
}
foreach ($api->components as $component) {
    $attrs = [];
    $slots = [];
    $handlers = [];
    $renderers = [];
    foreach ($component->props as $prop) {
        if ($prop->kind === 'renderer') {
            $renderers[$prop->name] = static fn() => new Text('render', 'Example');
        }
        if ($prop->kind === 'value' && !in_array($prop->name, ['class', 'children', 'component'], strict: true)) {
            $attrs[$prop->name] = null;
        }
    }
    foreach ($component->slots as $slot) {
        $slots[$slot] = new Text("slot-$slot", $slot);
    }
    foreach ($component->events as $event) {
        $handlers[$event] = static fn() => null;
    }
    $node = new Nsh('probe', $component->name, $attrs, handlers: $handlers, slots: $slots, renderers: $renderers);
    $props = $node->props();
    ensure(
        $props['component'] === $component->name
        && (array) $props['attributes'] === $attrs
        && $props['events'] === $component->events
        && ($props['renderers'] ?? []) === array_keys($renderers)
        && $node->slots() === $slots,
        "PHP binding mismatch: $component->name",
    );
}
foreach ($refs as $service) {
    Nsh::ref('probe')->call(substr($service, offset: 8));
}
ensure(array_column(NshCallbacks::calls(), 'method') === $refs, message: 'PHP ElementRef dispatch mismatch');
NshCallbacks::commitSnapshot();
// Check PHP request serialization without executing destructive native operations.
$then = static fn() => null;
$expected = [];
foreach ($api->components as $component) {
    foreach ($component->methods as $method) {
        Nsh::componentRef('probe')->call($method->name);
        $expected[] = ['Component.call', ['probe', $method->name]];
    }
}
foreach ($api->modules as $module) {
    foreach ($module->functions as $function) {
        Nsh::module($module->name, $function->name);
        $expected[] = ['Module.call', [$module->name, $function->name]];
    }
    foreach ($module->constants as $constant) {
        Nsh::constant($module->name, $constant, $then);
        $expected[] = ['Module.constant', [$module->name, $constant]];
    }
}
foreach ($api->classes as $class) {
    $object = new NshClass(['$nshClass' => 'probe', 'class' => $class->name]);
    foreach ($class->members as $member) {
        $name = $member->name;
        match ($member->kind) {
            'constructor' => NshClass::create($class->name),
            'static' => NshClass::staticCall($class->name, $name),
            'getter' => $object->get($name, $then),
            'setter' => $object->set($name, null),
            'method' => $object->call($name),
        };
        $expected[] = match ($member->kind) {
            'constructor' => ['Class.new', [$class->name]],
            'static' => ['Class.static', [$class->name, $name]],
            'getter' => ['Class.get', [$object->handle, $name]],
            'setter' => ['Class.set', [$object->handle, $name, null]],
            'method' => ['Class.call', [$object->handle, $name]],
        };
    }
}
foreach ($api->services as $service) {
    Nsh::call($service);
    $expected[] = [$service, []];
}
$requests = array_map(static fn($call) => [$call['method'], $call['arguments']], NshCallbacks::calls());
ensure($requests === $expected, message: 'PHP request serialization mismatch');
NshCallbacks::commitSnapshot();
$api->upstream = $core->source;
$api->target = trim($host[1]);
writeJson($report, $api);
echo count($api->components) . ' PHP component bindings, ' . count($refs) . " element methods\n";
echo "API inventory: $report\n";
if (array_key_exists(1, $argv)) {
    $binary = json_decode(output([$argv[1], '--nsh-api']), flags: JSON_THROW_ON_ERROR);
    $diff = array_diff($api->services, $binary->services);
    foreach (['components', 'modules', 'classes'] as $group) {
        $installed = array_column($binary->$group, null, 'name');
        foreach ($api->$group as $entry) {
            if (
                json_encode($installed[$entry->name] ?? null, JSON_THROW_ON_ERROR) !== json_encode(
                    $entry,
                    JSON_THROW_ON_ERROR,
                )
            ) {
                $diff[] = "{$group}.{$entry->name}";
            }
        }
    }
    ensure(!$diff, 'Missing or different SDK entries: ' . implode(', ', $diff));
    echo "SDK matches the source API.\n";
}
