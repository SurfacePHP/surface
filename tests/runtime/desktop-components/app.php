<?php

declare(strict_types=1);

use Surface\App;
use Surface\Charts\Charts;
use Surface\Column;
use Surface\Editor\Editor;
use Surface\EmojiPicker\EmojiPicker;
use Surface\Math\Math;
use Surface\Nsh;
use Surface\RichEditor\RichEditor;
use Surface\SyntaxHighlight\SyntaxHighlight;
use Surface\Terminal\Terminal;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

// The iOS simulator uses the installed Go application's private data directory.
// Desktop exports get a different output directory for each fresh process.
$desktop = getenv('SURFACE_TEST_OUTPUT');
$dir = $desktop ?: getenv('SURFACE_DATA_DIR');
$pass = $desktop ? (int) getenv('SURFACE_TEST_PASS') : 1;
$file = "$dir/components.json";
if (!$dir || !is_dir($dir) || file_exists($file) || !in_array($pass, [1, 2], true)) {
    throw new RuntimeException('Expected a clean component probe directory');
}

$rows = [['x' => 1, 'y' => 2], ['x' => 2, 'y' => 8], ['x' => 3, 'y' => 4]];
$dispatch = [];
$event = static function (string $key) use (&$dispatch): Closure {
    return static function ($value) use ($key, &$dispatch): void {
        $dispatch[] = [$key, $value];
    };
};
App::run(
    new Column('controls', [
        Editor::view('code', 'Original', 'php', $event('edit'), class: 'w-72 h-12'),
        RichEditor::view('doc', onChange: $event('rich'), class: 'w-72 h-12'),
        Terminal::view('term', $event('data'), $event('size'), 'w-72 h-16'),
        Editor::diff('diff', 'Before', 'After', 'w-72 h-16'),
        Charts::bar('bars', $rows, 'x', 'y', 'w-72 h-12 fill-blue-500'),
        Charts::line('line', $rows, 'x', 'y', 'w-72 h-12 stroke-blue-500'),
        Charts::plot('custom', array_reverse($rows), [new Nsh('mark', 'Bar', [
            'value' => 'y',
        ])], ['x' => 'x', 'y' => 'y', 'xScale' => ['type' => 'band']], 'w-72 h-12 fill-green-500'),
        Math::formula('formula', 'x^2', 'w-72 h-12'),
        Math::markdown('caption', '**Summary**', 'w-72 h-8'),
        SyntaxHighlight::code('syntax', 'echo "```";', 'php', 'w-72 h-12'),
        EmojiPicker::view('emoji', $event('select'), $event('cancel'), false, 'w-72 h-40'),
    ]),
    'Component probe',
    360,
    720,
);

// These are deliberately injected PHP events. Native reads and writes below
// go through component references on the live mounted tree.
$root = json_decode(App::snapshot(), flags: JSON_THROW_ON_ERROR)->root;
foreach ([
    ['code', 'change', ['value' => 'Manual']],
    ['doc', 'change', ['type' => 'doc']],
    ['term', 'data', ['data' => 'input']],
    ['term', 'resize', ['cols' => 48, 'rows' => 12]],
    ['emoji', 'select', ['emoji' => '😀']],
    ['emoji', 'cancel', null],
] as $input) {
    if (json_decode(App::dispatch(...$input), flags: JSON_THROW_ON_ERROR)->root != $root) {
        throw new RuntimeException('Unexpected tree change after an injected event');
    }
}
$rejected = [];
foreach ([
    'chart-list' => static fn() => Charts::plot('bad', ['x' => 1], []),
    'chart-row' => static fn() => Charts::plot('bad', [[1, 2]], []),
    'formula-empty' => static fn() => Math::formula('bad', '  '),
    'formula-delimiters' => static fn() => Math::formula('bad', '$$x$$'),
    'code-language' => static fn() => SyntaxHighlight::code('bad', 'echo', "php\njs"),
    'unsupported-event' => static fn() => App::dispatch('emoji', 'change', 'unexpected'),
    'unknown-node' => static fn() => App::dispatch('missing', 'select', 'unexpected'),
] as $key => $invalid) {
    try {
        $invalid();
        throw new RuntimeException("Accepted invalid input: $key");
    } catch (InvalidArgumentException) {
        $rejected[] = $key;
    }
}
$report = compact('pass', 'root', 'dispatch', 'rejected');

function componentSteps(int $pass): Generator
{
    yield 'edit' => static fn($done) => Editor::setValue('code', "Edited $pass", $done);
    $editor = yield 'value' => static fn($done) => Editor::value('code', $done);
    yield 'insert' => static fn($done) => RichEditor::insertText('doc', "Rich $pass", $done);
    $doc = yield 'document' => static fn($done) => RichEditor::document('doc', $done);
    $rich = $doc['content'][0]['content'][0]['text'];
    yield 'write' => static fn($done) => Terminal::write('term', 'Before', $done);
    $before = rtrim(yield 'before' => static fn($done) => Terminal::text('term', $done));
    yield 'reset' => static fn($done) => Terminal::reset('term', $done);
    $empty = trim(yield 'empty' => static fn($done) => Terminal::text('term', $done));
    yield 'rewrite' => static fn($done) => Terminal::write('term', "Done $pass", $done);
    $after = rtrim(yield 'after' => static fn($done) => Terminal::text('term', $done));
    $platform = yield 'platform' => static fn($done) => Nsh::call('Platform.info', [], $done);
    $os = $platform['os'];
    return compact('editor', 'rich', 'before', 'empty', 'after', 'os');
}

function runComponentStep(Generator $steps, array $report, string $file, bool $quit): void
{
    if (!$steps->valid()) {
        $report['native'] = $steps->getReturn();
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        if (file_put_contents("$file.tmp", $json) !== strlen($json) || !rename("$file.tmp", $file)) {
            throw new RuntimeException('Cannot record component results');
        }
        if ($quit) {
            Nsh::call('Application.quit');
        }
        return;
    }
    $step = $steps->key();
    $request = $steps->current();
    $done = static function ($value, $error) use ($steps, $step, &$report, $file, $quit): void {
        if ($error !== null || $steps->key() !== $step) {
            throw new RuntimeException("Failed or duplicate component response: $step");
        }
        $steps->send($value);
        runComponentStep($steps, $report, $file, $quit);
    };
    $report['requests'][$step] = $request($done);
}

runComponentStep(componentSteps($pass), $report, $file, (bool) $desktop);
