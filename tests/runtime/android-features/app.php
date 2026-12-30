<?php

declare(strict_types=1);

use Surface\App;
use Surface\Button;
use Surface\Charts\Charts;
use Surface\Column;
use Surface\Editor\Editor;
use Surface\EmojiPicker\EmojiPicker;
use Surface\Math\Math;
use Surface\Nsh;
use Surface\Photos\Photos;
use Surface\Push\Push;
use Surface\RichEditor\RichEditor;
use Surface\Row;
use Surface\Signal;
use Surface\Speech\Speech;
use Surface\SyntaxHighlight\SyntaxHighlight;
use Surface\Terminal\Terminal;
use Surface\Text;

require getenv('SURFACE_AUTOLOAD');
require __DIR__ . '/vendor/autoload.php';

// An isolated test APK. Only synthetic test input belongs in the log.
function record(string $key): Closure
{
    return static function ($value = null, $error = null) use ($key): void {
        error_log('FEATURE ' . json_encode([$key, $value, $error], JSON_THROW_ON_ERROR));
    };
}

function editors(): void
{
    Editor::setValue('code', 'Changed', static fn() => Editor::value('code', record('editor')));
    RichEditor::insertText('doc', 'Inserted', static fn() => RichEditor::document('doc', record('rich')));
    Terminal::write('term', 'Written', static fn() => Terminal::text('term', record('terminal')));
}

function inspectValues(): void
{
    Editor::value('code', record('read-code'));
    RichEditor::document('doc', record('read-rich'));
    Terminal::reset('term', static function () {
        Terminal::text('term', record('reset'));
        Terminal::write('term', 'After reset', static fn() => Terminal::text('term', record('rewritten')));
    });
}

function capabilities(): void
{
    Photos::access(record('photos'));
    Photos::requestAccess(record('access'));
    Photos::pickerAvailable(record('picker'));
    Nsh::componentRef('strip')->call('deselect', ['absent'], record('deselect'));
    Photos::recent(record('recent'));
    Photos::thumbnail('absent', 64, record('thumbnail'));
    Photos::load('absent', record('missing'));
    Photos::load('absent', record('picked'), picked: true);
    Photos::presentLimitedPicker(record('limited'));
    Photos::nextChange(record('next-photo'));
    Push::available(record('push'));
    Push::token(record('token'));
    Push::register(record('register'));
    Push::closeThread('sample', record('close'));
    Push::completeBackground('absent', then: record('completion'));
    Push::setPresentation(false, true, false, true, then: static function () {
        Push::presentation(record('global'));
        Push::setPresentation(true, true, false, false, 'sample', static function () {
            Push::presentation(static function ($value, $error) {
                record('custom')($value, $error);
                Push::resetThread('sample', static fn() => Push::presentation(record('cleared'), 'sample'));
            }, 'sample');
        });
    });
    Speech::available(record('speech'));
}

function transcript(string $id): void
{
    Speech::next($id, static function ($event, $error) use ($id) {
        record('event')($event, $error);
        if ($error === null && $event !== null && $event['type'] !== 'end') {
            transcript($id);
        }
    });
}

$page = new Signal('Edit', key: false);
$session = new Signal('', key: false);
$start = static function (string $language) use ($session) {
    Speech::recognize(static function ($id, $error) use ($session) {
        record('session')($id, $error);
        if ($id !== null) {
            $session->value = $id;
            transcript($id);
        }
    }, $language);
};
$rows = [['x' => 1, 'y' => 2], ['x' => 2, 'y' => 8], ['x' => 3, 'y' => 4]];
$nav = array_map(static fn($name) => new Button("nav-$name", $name, static fn() => $page->set(
    $name === 'Plots' && $page->value === 'Plots' ? 'Custom' : $name,
)), ['Edit', 'Plots', 'Events']);
App::run(
    static fn() => new Column(
        'root',
        [
            new Row('nav', $nav, spacing: 8),
            ...match ($page->value) {
                'Edit' => [
                    new Row(
                        'commands',
                        [
                            new Button('set', 'Write', editors(...)),
                            new Button('read', 'Inspect', inspectValues(...)),
                            new Button('focus', 'Focus', static fn() => Nsh::componentRef('term')->call(
                                'focus',
                                then: record('focused'),
                            )),
                        ],
                        spacing: 8,
                    ),
                    Editor::view('code', 'Original', 'php', onChange: record('code-change'), class: 'w-96 h-24'),
                    RichEditor::view('doc', onChange: record('rich-change'), class: 'w-96 h-24'),
                    Terminal::view(
                        'term',
                        onData: record('term-input'),
                        onResize: record('term-size'),
                        class: 'w-96 h-24',
                    ),
                    Editor::diff('diff', 'Before', 'After', 'w-96 h-28'),
                ],
                'Plots' => [
                    Charts::bar('bars', $rows, 'x', 'y', 'w-96 h-32 fill-blue-500'),
                    Charts::line('line', $rows, 'x', 'y', 'w-96 h-32 stroke-blue-500'),
                    Math::formula('formula', '\frac{1}{2} + x^2', 'w-96 h-16'),
                    Math::markdown('caption', '**Summary**', 'w-96 h-12'),
                    SyntaxHighlight::code('syntax', '<?php echo "Surface";', 'php', 'w-96 h-16'),
                    EmojiPicker::view('emoji', record('emoji'), record('cancel'), class: 'w-96 h-72'),
                ],
                'Custom' => [
                    Charts::plot(
                        'custom',
                        [['x' => 1, 'y' => 8], ['x' => 2, 'y' => 4], ['x' => 3, 'y' => 2]],
                        [new Nsh('mark', 'Bar', ['value' => 'y'])],
                        ['x' => 'x', 'y' => 'y', 'xScale' => ['type' => 'band']],
                        'w-96 h-32 fill-blue-500',
                    ),
                    new Button('back', 'Back', static fn() => $page->set('Plots')),
                ],
                'Events' => [
                    new Button('capabilities', 'Capabilities', capabilities(...)),
                    new Button('push', 'Press', static fn() => Push::nextEvent(record('press'))),
                    new Button('listen', 'Listen', static fn() => $start('en-US')),
                    new Button('pending', 'Pending', static fn() => $start('en-CA')),
                    new Button('stop', 'Stop', static fn() => Speech::stop($session->value, record('stop'))),
                    new Button('abort', 'Abort', static fn() => Speech::abort($session->value, record('abort'))),
                    new Button('again', 'Expired', static fn() => Speech::next($session->value, record('expired'))),
                    new Text('session', $session->value === '' ? 'Idle' : "Session $session->value"),
                    Photos::picker('strip', record('selection'), limit: 2),
                ],
            },
        ],
        padding: 12,
        spacing: 8,
    ),
    'NSH on Android',
);
