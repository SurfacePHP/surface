<?php

declare(strict_types=1);

require_once __DIR__ . '/build.php';

const COMPONENT_PACKAGES = ['charts', 'editor', 'emoji-picker', 'math', 'rich-editor', 'syntax-highlight', 'terminal'];
const COMPONENT_REQUESTS = ['edit', 'value', 'insert', 'document', 'write', 'before', 'reset', 'empty', 'rewrite', 'after', 'platform'];

// Keep the protocol expectation independent of the installed PHP wrappers.
function expectedComponents(string $os, int $pass, array $requests): array
{
    $node = static function (string $id, string $component, array $attrs = [], string $class = '',
        array $events = [], bool $ref = false, array $children = []): array {
        $props = ['component' => $component, 'attributes' => (object) $attrs, 'events' => $events];
        if ($ref) {
            $props['componentRef'] = true;
        }
        if ($class !== '') {
            $props['class'] = $class;
        }
        return ['id' => $id, 'type' => 'nsh', 'props' => $props, 'children' => $children];
    };
    $rows = [['x' => 1, 'y' => 2], ['x' => 2, 'y' => 8], ['x' => 3, 'y' => 4]];
    $axes = ['x' => 'x', 'y' => 'y'];
    $band = $axes + ['xScale' => ['type' => 'band']];
    $children = [
        $node('code', 'Editor', ['defaultValue' => 'Original', 'readOnly' => false, 'language' => 'php'], 'w-72 h-12', ['change'], true),
        $node('doc', 'RichEditor', ['editable' => true], 'w-72 h-12', ['change'], true),
        $node('term', 'Terminal', [], 'w-72 h-16', ['data', 'resize'], true),
        $node('diff', 'DiffView', ['oldValue' => 'Before', 'newValue' => 'After'], 'w-72 h-16', [], true),
        $node('bars', 'Plot', ['data' => $rows] + $band, 'w-72 h-12 fill-blue-500',
            children: [$node('bars-bar', 'Bar', ['value' => 'y'])]),
        $node('line', 'Plot', ['data' => $rows] + $axes, 'w-72 h-12 stroke-blue-500',
            children: [$node('line-line', 'Line')]),
        $node('custom', 'Plot', ['data' => array_reverse($rows)] + $band, 'w-72 h-12 fill-green-500',
            children: [$node('mark', 'Bar', ['value' => 'y'])]),
        $node('formula', 'TextView', ['markdown' => "$$\nx^2\n$$"], 'w-72 h-12'),
        $node('caption', 'TextView', ['markdown' => '**Summary**'], 'w-72 h-8'),
        $node('syntax', 'TextView', ['markdown' => "````php\necho \"```\";\n````"], 'w-72 h-12'),
        $node('emoji', 'EmojiPicker', ['searchable' => false], 'w-72 h-40', ['select', 'cancel'], true),
    ];
    $root = ['id' => 'controls', 'type' => 'column', 'props' => ['spacing' => 0, 'padding' => 0], 'children' => $children];
    $dispatch = [['edit', ['value' => 'Manual']], ['rich', ['type' => 'doc']], ['data', ['data' => 'input']],
        ['size', ['cols' => 48, 'rows' => 12]], ['select', ['emoji' => '😀']], ['cancel', null]];
    $rejected = ['chart-list', 'chart-row', 'formula-empty', 'formula-delimiters', 'code-language', 'unsupported-event', 'unknown-node'];
    $native = ['editor' => "Edited $pass", 'rich' => "Rich $pass", 'before' => 'Before', 'empty' => '', 'after' => "Done $pass", 'os' => $os];
    return compact('pass', 'root', 'dispatch', 'rejected', 'requests', 'native');
}

function rcComponents(object $report, string $os, int $pass): array
{
    $ids = (array) $report->requests;
    ensure(in_array($os, ['linux', 'windows', 'macos', 'ios'], true) && in_array($pass, [1, 2], true)
        && array_keys($ids) === COMPONENT_REQUESTS && count(array_unique($ids)) === count(COMPONENT_REQUESTS)
        && array_all($ids, fn($id) => is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id)),
        'Different component requests');
    $expected = expectedComponents($os, $pass, $ids);
    ensure(json_encode($report, JSON_THROW_ON_ERROR) === json_encode($expected, JSON_THROW_ON_ERROR),
        'Changed component tree, events, input checks or native readback');
    return ['packages' => COMPONENT_PACKAGES, 'snapshot' => hash('sha256', json_encode($report->root, JSON_THROW_ON_ERROR)),
        'views' => count($report->root->children), 'injectedEvents' => count($report->dispatch),
        'rejections' => count($report->rejected), 'native' => $report->native, 'calls' => count($ids)];
}
